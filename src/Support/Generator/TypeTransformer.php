<?php

namespace Dedoc\Scramble\Support\Generator;

use Dedoc\Scramble\Diagnostics\PhpDoc\Pd001RedundantTypeAnnotationDiagnostic;
use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Infer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\Combined\AllOf;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\MixedType;
use Dedoc\Scramble\Support\Generator\Types\NullType;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType;
use Dedoc\Scramble\Support\Helpers\ExamplesExtractor;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\AbstractTypeVisitor;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\Contracts\LateResolvingType;
use Dedoc\Scramble\Support\Type\Literal\LiteralFloatType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\ObjectType as InferObjectType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeHelper;
use Dedoc\Scramble\Support\Type\TypeTraverser;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType as InferUnknownType;
use Dedoc\Scramble\Support\Utils;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use PHPStan\PhpDocParser\Ast\PhpDoc\DeprecatedTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use WeakMap;

/**
 * Transforms PHP type to OpenAPI schema type.
 */
class TypeTransformer
{
    /** @var array<string, OpenApiType> */
    private array $cache = [];

    /** @var TypeToSchemaExtension[] */
    private array $typeToSchemaExtensions;

    /** @var ExceptionToResponseExtension[] */
    private array $exceptionToResponseExtensions;

    /**
     * @param  class-string<TypeToSchemaExtension>[]  $typeToSchemaExtensionsClasses
     * @param  class-string<ExceptionToResponseExtension>[]  $exceptionToResponseExtensionsClasses
     */
    public function __construct(
        private Infer $infer,
        public readonly OpenApiContext $context,
        array $typeToSchemaExtensionsClasses = [],
        array $exceptionToResponseExtensionsClasses = []
    ) {
        $this->typeToSchemaExtensions = collect($typeToSchemaExtensionsClasses)
            ->map(function ($extensionClass) {
                return new $extensionClass($this->infer, $this, $this->getComponents(), $this->context);
            })
            ->all();

        $this->exceptionToResponseExtensions = collect($exceptionToResponseExtensionsClasses)
            ->map(function ($extensionClass) {
                return new $extensionClass($this->infer, $this, $this->getComponents(), $this->context);
            })
            ->all();
    }

    public function getComponents(): Components
    {
        return $this->context->openApi->components;
    }

    /**
     * @param  callable(): (?OpenApiType)  $schemaFactory
     */
    public function getOrCreateSchemaReference(?Reference $reference, callable $schemaFactory): OpenApiType
    {
        if (! $reference) {
            return $schemaFactory() ?: new UnknownType;
        }

        if ($this->context->references->schemas->has($reference->fullName)) {
            return $this->context->references->schemas->add($reference->fullName, $reference);
        }

        $reference = $this->context->references->schemas->add($reference->fullName, $reference);

        $this->getComponents()->addSchema($reference->fullName, Schema::fromType(new UnknownType));

        $handledType = $schemaFactory();

        if ($handledType) {
            $this->getComponents()->addSchema($reference->fullName, Schema::fromType($handledType));
        } else {
            $this->getComponents()->removeSchema($reference->fullName);
        }

        return $reference;
    }

    public function transform(Type $type): OpenApiType
    {
        $type = $this->prepareTypeForSchema($type);

        $openApiType = $this->shouldCache($type)
            ? $this->transformCached($type)
            : $this->transformUncached($type);

        return $this->applyTypeAttributes($openApiType, $type);
    }

    private function prepareTypeForSchema(Type $type): Type
    {
        $pendingLateTypes = new WeakMap;
        $type = $this->unwrapTemplates($type, $pendingLateTypes);

        return (new TypeTraverser([
            new class($pendingLateTypes) extends AbstractTypeVisitor
            {
                /** @param WeakMap<Type, bool> $pendingLateTypes */
                public function __construct(private WeakMap $pendingLateTypes) {}

                public function leave(Type $type): ?Type
                {
                    if (isset($this->pendingLateTypes[$type]) && $type instanceof LateResolvingType && $type->isResolvable()) {
                        return $type->resolve()->mergeAttributes($type->attributes());
                    }

                    return null;
                }
            },
        ]))->traverse($type);
    }

    /** @param WeakMap<Type, bool> $pendingLateTypes */
    private function unwrapTemplates(Type $type, WeakMap $pendingLateTypes): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($pendingLateTypes) {
            if ($t instanceof TemplateType) {
                return $this->unwrapTemplates($t->is ? clone $t->is : new InferUnknownType, $pendingLateTypes);
            }

            // Only finish operations that were waiting for inputs before bound substitution.
            if ($t instanceof LateResolvingType && ! $t->isResolvable()) {
                $pendingLateTypes[$t] = true;
            }

            return $t;
        });
    }

    private function getCacheKey(Type $type): string
    {
        if ($type instanceof TemplateType && $type->is) {
            $type = $type->is;
        }

        return $type::class.'|'.$type->toString();
    }

    private function shouldCache(Type $type): bool
    {
        $attributesHandledAfterCache = array_flip(['docNode', 'format', 'file', 'line']);

        return ! array_diff_key($type->attributes(), $attributesHandledAfterCache)
            && ! $type instanceof ArrayItemType_
            && ! $type instanceof \Dedoc\Scramble\Support\Type\KeyedArrayType
            && ! $type instanceof \Dedoc\Scramble\Support\Type\ArrayType
            && ! $type instanceof Union
            && ! $type instanceof \Dedoc\Scramble\Support\Type\IntersectionType
            && ! $this->isJsonResourceType($type);
    }

    private function isJsonResourceType(Type $type): bool
    {
        return $type instanceof InferObjectType && $type->isInstanceOf(JsonResource::class);
    }

    private function transformCached(Type $type): OpenApiType
    {
        if ($type instanceof TemplateType && $type->is) {
            $type = $type->is;
        }

        $key = $this->getCacheKey($type);

        if (isset($this->cache[$key])) {
            $openApiType = $this->cache[$key]->clone();
            $this->registerReferences($openApiType);

            return $openApiType;
        }

        $openApiType = $this->transformUncached($type);
        $this->cache[$key] = $openApiType->clone();

        return $openApiType;
    }

    private function registerReferences(OpenApiType $type): void
    {
        if ($type instanceof Reference) {
            $this->context->references->schemas->add($type->fullName, $type);

            return;
        }

        if ($type instanceof ArrayType) {
            $this->registerReferences($type->items);

            foreach ($type->prefixItems as $item) {
                $this->registerReferences($item);
            }

            return;
        }

        if ($type instanceof ObjectType) {
            foreach ($type->properties as $property) {
                if ($property) {
                    $this->registerReferences($property);
                }
            }

            if ($type->additionalProperties) {
                $this->registerReferences($type->additionalProperties);
            }

            return;
        }

        if ($type instanceof AnyOf || $type instanceof AllOf) {
            foreach ($type->items as $item) {
                $this->registerReferences($item);
            }
        }
    }

    private function transformUncached(Type $type): OpenApiType
    {
        if ($type instanceof TemplateType && $type->is) {
            $type = $type->is;
        }

        $openApiType = new UnknownType;

        if (
            $type instanceof \Dedoc\Scramble\Support\Type\KeyedArrayType
            && $type->isList
        ) {
            $openApiType = $this->transformListType($type);
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\KeyedArrayType) {
            $openApiType = $this->transformKeyedArrayType($type);
        } elseif (
            $type instanceof \Dedoc\Scramble\Support\Type\ArrayType
        ) {
            $keyType = $this->transform($type->key);

            if ($keyType instanceof IntegerType) {
                $openApiType = (new ArrayType)->setItems($this->transform($type->value));
            } else {
                $openApiType = (new ObjectType)
                    ->additionalProperties($this->transform($type->value));
            }
        } elseif ($type instanceof ArrayItemType_) {
            $typeValue = clone $type->value;

            /** @var PhpDocNode|null $valueDocNode */
            $valueDocNode = $type->value->getAttribute('docNode');
            /** @var PhpDocNode|null $arrayItemDocNode */
            $arrayItemDocNode = $type->getAttribute('docNode');

            if ($valueDocNode || $arrayItemDocNode) {
                $docNode = new PhpDocNode([
                    ...($arrayItemDocNode?->children ?: []),
                    ...($valueDocNode?->children ?: []),
                ]);
                PhpDoc::addSummaryAttributes($docNode);

                $typeValue->setAttribute('docNode', $docNode);
            }

            $openApiType = $this->transform($typeValue);

            // @todo use PhpDocSchemaTransformer

            /** @var PhpDocNode|null $docNode */
            $docNode = $typeValue->getAttribute('docNode');

            if ($docNode) {
                $varNode = array_values($docNode->getVarTagValues())[0] ?? null;

                if ($varNode) {
                    $phpDocType = PhpDocTypeHelper::toType($varNode->type);

                    $this->reportRedundantArrayItemPhpDoc($type, $phpDocType);

                    $openApiType = $this->transform($phpDocType);
                }

                $commentDescription = trim($docNode->getAttribute('summary').' '.$docNode->getAttribute('description')); // @phpstan-ignore binaryOp.invalid, binaryOp.invalid
                $varNodeDescription = $varNode && $varNode->description ? trim($varNode->description) : '';
                if ($commentDescription || $varNodeDescription) {
                    $openApiType->setDescription(implode('. ', array_filter([$varNodeDescription, $commentDescription])));
                }

                if ($examples = ExamplesExtractor::make($docNode)->extract(preferString: $openApiType instanceof StringType)) {
                    $openApiType->examples($examples);
                }

                if ($default = ExamplesExtractor::make($docNode, '@default')->extract(preferString: $openApiType instanceof StringType)) {
                    $openApiType->default($default[0]);
                }

                $deprecated = array_values($docNode->getTagsByName('@deprecated'))[0]->value ?? null;
                if ($deprecated instanceof DeprecatedTagValueNode) {
                    $openApiType->deprecated(true);

                    if ($deprecated->description) {
                        $openApiType->setDescription(implode(' ', array_filter([
                            $openApiType->description,
                            $deprecated->description,
                        ])));
                    }
                }

                if ($format = array_values($docNode->getTagsByName('@format'))[0]->value->value ?? null) {
                    $openApiType->format($format);
                }
            }
        } elseif ($type instanceof Union) {
            if (count($type->types) === 2 && collect($type->types)->contains(fn ($t) => $t instanceof \Dedoc\Scramble\Support\Type\NullType)) {
                $notNullType = collect($type->types)->first(fn ($t) => ! ($t instanceof \Dedoc\Scramble\Support\Type\NullType));
                if ($notNullType) {
                    $openApiType = $this->transform($notNullType)->nullable(true);
                } else {
                    $openApiType = new NullType;
                }
            } else {
                [$literals, $otherTypes] = collect($type->types)
                    ->partition(fn ($t) => $t instanceof LiteralStringType || $t instanceof LiteralIntegerType)
                    ->all();

                [$stringLiterals, $integerLiterals] = collect($literals)
                    ->partition(fn ($t) => $t instanceof LiteralStringType)
                    ->all();

                $items = array_map($this->transform(...), $otherTypes->values()->toArray()); // @phpstan-ignore argument.type
                $literalSchemas = [];

                if ($stringLiterals->count()) {
                    $items[] = $literalSchemas[] = (new StringType)->enum(
                        $stringLiterals->map->value->unique()->values()->toArray() // @phpstan-ignore property.notFound
                    );
                }

                if ($integerLiterals->count()) {
                    $items[] = $literalSchemas[] = (new IntegerType)->enum(
                        $integerLiterals->map->value->unique()->values()->toArray() // @phpstan-ignore property.notFound
                    );
                }

                // In case $otherTypes consist just of null and there is string or integer literals, make type nullable
                $otherTypesIsNullable = count($otherTypes) === 1 && collect($otherTypes)->contains(fn ($t) => $t instanceof \Dedoc\Scramble\Support\Type\NullType);
                if ($otherTypesIsNullable && ($stringLiterals->count() || $integerLiterals->count())) {
                    $items = array_map(fn ($s) => $s->nullable(true), $literalSchemas);
                }

                // Removing duplicated schemas before making a resulting AnyOf type.
                $uniqueItems = collect($items)->unique(fn ($i) => json_encode($i->toArray()))->values()->all();
                $nonNullUniqueItems = array_values(array_filter($uniqueItems, fn ($i) => ! $i instanceof NullType));

                if (count($uniqueItems) === 2 && count($nonNullUniqueItems) === 1) {
                    $openApiType = $nonNullUniqueItems[0]->nullable(true);
                } else {
                    $openApiType = count($uniqueItems) === 1 ? $uniqueItems[0] : (new AnyOf)->setItems($uniqueItems);
                }
            }
        } elseif ($type instanceof LiteralStringType) {
            $openApiType = (new StringType)->const($type->value);
        } elseif ($type instanceof LiteralIntegerType) {
            $openApiType = (new IntegerType)->const($type->value);
        } elseif ($type instanceof LiteralFloatType) {
            $openApiType = (new NumberType)->const($type->value);
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\StringType) {
            $openApiType = new StringType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\FloatType) {
            $openApiType = new NumberType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\IntegerRangeType) {
            $openApiType = new IntegerType;

            if ($type->min !== null) {
                $openApiType->setMin($type->min);
            }

            if ($type->max !== null) {
                $openApiType->setMax($type->max);
            }
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\IntegerType) {
            $openApiType = new IntegerType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\BooleanType) {
            $openApiType = new BooleanType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\NullType) {
            $openApiType = new NullType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\MixedType) {
            $openApiType = new MixedType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\ObjectType) {
            $openApiType = new ObjectType;
        } elseif ($type instanceof \Dedoc\Scramble\Support\Type\IntersectionType) {
            $openApiType = (new AllOf)->setItems(array_map(
                fn ($t) => $this->transform($t),
                $type->types,
            ));
        }

        if ($typeHandledByExtension = $this->handleUsingExtensions($type)) {
            $openApiType = $typeHandledByExtension;
        }

        return $openApiType;
    }

    private function applyTypeAttributes(OpenApiType $openApiType, Type $type): OpenApiType
    {
        if ($type->hasAttribute('format')) {
            $openApiType->format($type->getAttribute('format'));
        }

        if ($type->hasAttribute('file')) {
            $openApiType->setAttribute('file', $type->getAttribute('file'));
        }

        if ($type->hasAttribute('line')) {
            $openApiType->setAttribute('line', $type->getAttribute('line'));
        }

        return $openApiType;
    }

    private function handleUsingExtensions(Type $type): OpenApiType|Reference|null
    {
        $extension = collect($this->typeToSchemaExtensions)
            ->filter(fn ($ext) => method_exists($ext, 'shouldHandle') && $ext->shouldHandle($type))
            ->values()
            ->last();

        if (! $extension) {
            return null;
        }

        /** @var Reference|null $reference */
        $reference = method_exists($extension, 'reference')
            ? $extension->reference($type)
            : null;

        if ($reference && $this->context->references->schemas->has($reference->fullName)) {
            return $this->context->references->schemas->add($reference->fullName, $reference);
        }

        if ($reference) {
            $reference = $this->context->references->schemas->add($reference->fullName, $reference);

            $this->getComponents()->addSchema($reference->fullName, Schema::fromType(new UnknownType));
        }

        $handledType = $extension->toSchema($type);

        if ($handledType && $reference) {
            $this->getComponents()->addSchema($reference->fullName, Schema::fromType($handledType));
        }

        /*
        * If we couldn't handle a type, the reference is removed.
        */
        if (! $handledType && $reference) {
            $this->getComponents()->removeSchema($reference->fullName);
        }

        return $reference ?: $handledType;
    }

    public function toResponse(Type $type): Response|Reference|null
    {
        $type = $this->prepareTypeForSchema($type);

        // In case of union type being returned and all of its types resulting in the same response, we want to make
        // sure to take only unique types to avoid having the same types in the response.
        if ($type instanceof Union) {
            $uniqueItems = collect($type->types)->unique(fn ($i) => json_encode($this->transform($i)->toArray()))->values()->all();
            $type = count($uniqueItems) === 1 ? $uniqueItems[0] : Union::wrap($uniqueItems);
        }

        if (! $response = $this->handleResponseUsingExtensions($type)) {
            if ($type->isInstanceOf(\Throwable::class)) {
                return null;
            }

            $response = Response::make(200)
                ->setContent(
                    'application/json',
                    Schema::fromType($this->transform($type)),
                );
        }

        if (
            ($docNode = $type->getAttribute('docNode'))
            && (
                $docNode->getTagsByName('@description')
                || $docNode->getTagsByName('@status')
                || $docNode->getAttribute('hasBodyTag')
            )
        ) {
            /** @var PhpDocNode $docNode */
            $descriptionTag = array_values($docNode->getTagsByName('@description'))[0] ?? null;
            $description = $descriptionTag
                ? trim((string) $descriptionTag->value)
                : (string) Str::of($docNode->getAttribute('summary') ?: '') // @phpstan-ignore argument.type
                    ->append("\n\n".($docNode->getAttribute('description') ?: '')) // @phpstan-ignore binaryOp.invalid
                    ->trim();

            if ($descriptionTag || $description !== '') {
                $response->setDescription(Str::replace('$0', $response->description, $description));
            }

            if ($statusTag = array_values($docNode->getTagsByName('@status'))[0] ?? null) {
                $response->code = (int) $statusTag->value->value;
            }

            if ($docNode->getAttribute('hasBodyTag') && ($varType = $docNode->getVarTagValues()[0]->type ?? null)) {
                $type = PhpDocTypeHelper::toType($varType);

                $typeResponse = $this->toResponse($type);

                if ($typeResponse instanceof Reference) {
                    $typeResponse = Utils::deepCopy($typeResponse->resolve());
                }

                if ($typeResponse instanceof Response) {
                    $response->setContent('application/json', $typeResponse->getContent('application/json'));
                }
            }
        }

        return $response;
    }

    private function handleResponseUsingExtensions(Type $type): Response|Reference|null
    {
        if (! $type->isInstanceOf(\Throwable::class)) {
            foreach (array_reverse($this->typeToSchemaExtensions) as $extension) {
                if (! method_exists($extension, 'shouldHandle')) {
                    continue;
                }

                if (! $extension->shouldHandle($type)) {
                    continue;
                }

                if ($response = $extension->toResponse($type)) {
                    return $response;
                }
            }
        }

        // We want latter registered extensions to have a higher priority to allow custom extensions to override default ones.
        $extension = collect($this->exceptionToResponseExtensions)
            ->filter(fn (ExceptionToResponseExtension $ext) => method_exists($ext, 'shouldHandle') && $ext->shouldHandle($type))
            ->reverse()
            ->first();

        if (! $extension) {
            return null;
        }

        /** @var Reference|null $reference */
        $reference = method_exists($extension, 'reference')
            ? $extension->reference($type)
            : null;

        if ($reference && $this->getComponents()->has($reference)) {
            return $reference;
        }

        if ($response = $extension->toResponse($type)) {
            if ($reference) {
                return $this->getComponents()->add($reference, $response);
            }

            return $response;
        }

        return null;
    }

    private function reportRedundantArrayItemPhpDoc(ArrayItemType_ $item, Type $phpDocType): void
    {
        if (! $this->shouldReportRedundantPhpDocType($item->value, $phpDocType)) {
            return;
        }

        $this->context->diagnostics->reportOnce(
            Pd001RedundantTypeAnnotationDiagnostic::fromArrayItemType($item)
        );
    }

    private function shouldReportRedundantPhpDocType(Type $inferred, Type $phpDoc): bool
    {
        if ($inferred instanceof TemplateType && $inferred->is) {
            $inferred = $inferred->is;
        }

        if ($inferred instanceof InferUnknownType) {
            return false;
        }

        return $phpDoc->isSame($inferred)
            || $inferred->toString() === $phpDoc->toString()
            || (
                TypeHelper::countKnownTypes($phpDoc) === TypeHelper::countKnownTypes($inferred)
                && $phpDoc->accepts($inferred)
            );
    }

    private function transformListType(\Dedoc\Scramble\Support\Type\KeyedArrayType $type): ArrayType
    {
        $visibleItems = collect($type->items)
            ->reject(fn (ArrayItemType_ $item) => $this->isHiddenArrayItem($item))
            ->values();

        $schema = (new ArrayType)
            ->setPrefixItems($visibleItems->map(fn (ArrayItemType_ $item) => $this->transform($item->value))->all());

        if ($type->unsealed instanceof \Dedoc\Scramble\Support\Type\ArrayType) {
            $schema->setItems($this->transform($type->unsealed->value));
            $minimumItems = $visibleItems->reject(fn (ArrayItemType_ $item) => $item->isOptional)->count();

            return $minimumItems ? $schema->setMin($minimumItems) : $schema;
        }

        return $schema->setMin($visibleItems->count())->setMax($visibleItems->count());
    }

    private function transformKeyedArrayType(\Dedoc\Scramble\Support\Type\KeyedArrayType $type): OpenApiType
    {
        /** @var array<string, Type[]> $propertyTypes */
        $propertyTypes = [];
        $stringPropertyKeys = [];
        $requiredKeys = [];
        $additionalPropertiesTypes = $type->unsealed instanceof \Dedoc\Scramble\Support\Type\ArrayType
            ? [$type->unsealed->value]
            : [];
        $nextNumericKey = null;
        $hasUnknownNumericKeys = false;

        foreach ($type->items as $item) {
            $hidden = $this->isHiddenArrayItem($item);

            if ($item->shouldUnpack) {
                $this->applySpread($item, $hidden, $propertyTypes, $stringPropertyKeys, $additionalPropertiesTypes, $hasUnknownNumericKeys);

                continue;
            }

            $key = $this->nextItemKey($item, $nextNumericKey, $hasUnknownNumericKeys);

            if ($key === null) {
                if (! $hidden) {
                    $additionalPropertiesTypes[] = $item->value;
                }

                continue;
            }

            // Hidden items still consume numeric keys (above), then leave the schema.
            if ($hidden) {
                continue;
            }

            $key = (string) $key;
            $propertyTypes[$key] = [$item];
            if (! $item->isOptional) {
                $requiredKeys[] = $key;
            }
            if (is_string($item->key)) {
                $stringPropertyKeys[$key] = $key;
            }
        }

        $openApiType = new ObjectType;
        $openApiType->properties = array_map(
            fn (array $types) => $this->transform(Union::wrap($types)),
            $propertyTypes,
        );
        $openApiType->setRequired($requiredKeys);

        if ($additionalPropertiesTypes) {
            $openApiType->additionalProperties(
                $this->transform(Union::wrap($additionalPropertiesTypes))
            );
        }

        return $openApiType;
    }

    /**
     * @param  array<string, Type[]>  $propertyTypes
     * @param  array<string, string>  $stringPropertyKeys
     * @param  Type[]  $additionalPropertiesTypes
     */
    private function applySpread(
        ArrayItemType_ $item,
        bool $hidden,
        array &$propertyTypes,
        array $stringPropertyKeys,
        array &$additionalPropertiesTypes,
        bool &$hasUnknownNumericKeys,
    ): void {
        $itemValue = $item->value instanceof TemplateType && $item->value->is
            ? $item->value->is
            : $item->value;
        $spread = $itemValue instanceof \Dedoc\Scramble\Support\Type\ArrayType ? $itemValue : null;

        $hasUnknownNumericKeys = $hasUnknownNumericKeys
            || ! $spread?->key instanceof \Dedoc\Scramble\Support\Type\StringType;

        if ($hidden) {
            return;
        }

        $additionalPropertyType = $spread?->value ?? new \Dedoc\Scramble\Support\Type\MixedType;
        $additionalPropertiesTypes[] = $additionalPropertyType;

        if (! $spread?->key instanceof \Dedoc\Scramble\Support\Type\IntegerType) {
            foreach ($stringPropertyKeys as $key) {
                $propertyTypes[$key][] = $additionalPropertyType;
            }
        }
    }

    private function nextItemKey(ArrayItemType_ $item, ?int &$nextNumericKey, bool $hasUnknownNumericKeys): string|int|null
    {
        $key = $item->key;

        if ($key === null) {
            if ($item->keyType || $hasUnknownNumericKeys) {
                return null;
            }

            $key = $nextNumericKey ?? 0;
            $nextNumericKey = $key + 1;

            return $key;
        }

        if (is_int($key) && ($nextNumericKey === null || $key >= $nextNumericKey)) {
            $nextNumericKey = $key + 1;
        }

        return $key;
    }

    private function isHiddenArrayItem(ArrayItemType_ $item): bool
    {
        /** @var PhpDocNode|null $arrayItemDocNode */
        $arrayItemDocNode = $item->getAttribute('docNode');
        /** @var PhpDocNode|null $valueDocNode */
        $valueDocNode = $item->value->getAttribute('docNode');

        foreach ([$arrayItemDocNode, $valueDocNode] as $docNode) {
            if ($docNode && count($docNode->getTagsByName('@hidden')) > 0) {
                return true;
            }
        }

        return false;
    }
}
