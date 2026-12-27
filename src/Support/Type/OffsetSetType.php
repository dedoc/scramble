<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Support\Type\Contracts\LateResolvingType;
use Dedoc\Scramble\Support\Type\Contracts\LiteralString;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Illuminate\Support\Arr;

class OffsetSetType extends AbstractType implements LateResolvingType
{
    public function __construct(
        public Type $type,
        public Type $offset,
        public Type $value,
    ) {}

    public function nodes(): array
    {
        return ['type', 'offset', 'value'];
    }

    public function resolve(): Type
    {
        if (! $this->offset instanceof KeyedArrayType) {
            return new UnknownType;
        }

        if ($this->type instanceof Union) {
            return TypeHelper::mergeTypes(...array_map(
                fn (Type $type) => (new self($type, $this->offset, $this->value))->resolve(),
                $this->type->types,
            ));
        }

        if ($this->type instanceof ConditionalType) {
            $type = $this->type;

            if ($type->isResolvable()) {
                return (new self($type->resolve(), $this->offset, $this->value))->resolve();
            }

            return new ConditionalType(
                $type->subject,
                $type->checkType,
                (new self($type->ifTrue, $this->offset, $this->value))->resolve(),
                (new self($type->ifFalse, $this->offset, $this->value))->resolve(),
                $type->negated,
            );
        }

        if (! $this->type instanceof KeyedArrayType && ! $this->type instanceof ArrayType) {
            return new UnknownType;
        }

        $path = $this->normalizePath($this->offset);
        $result = $this->type->clone();

        return $this->applyPath($result, $path, $this->value);
    }

    public function acceptedBy(Type $otherType): bool
    {
        return $otherType instanceof ArrayType
            || $otherType instanceof KeyedArrayType
            || $otherType instanceof OffsetSetType
            || $otherType instanceof OffsetUnsetType;
    }

    public function isResolvable(): bool
    {
        $targetResolvable = TypeHelper::isResolvable($this->type)
            || (
                $this->type instanceof ConditionalType
                && TypeHelper::isResolvable($this->type->ifTrue)
                && TypeHelper::isResolvable($this->type->ifFalse)
            );

        return $targetResolvable
            && TypeHelper::isResolvable($this->offset)
            && TypeHelper::isResolvable($this->value);
    }

    public function isSame(Type $type)
    {
        return false;
    }

    public function toString(): string
    {
        return 'OffsetSet<'.$this->type->toString().', '.$this->offset->toString().', '.$this->value->toString().'>';
    }

    /**
     * @param  list<int|string|null|Type>  $path
     */
    private function applyPath(ArrayType|KeyedArrayType &$target, array $path, Type $value): ArrayType|KeyedArrayType
    {
        if (count($path) === 0) {
            return $target;
        }

        $pathItem = array_shift($path);

        if ($pathItem instanceof Type || $target instanceof ArrayType) {
            // Build the value below this key before widening the containing array.
            $written = $value;
            if ($path) {
                $written = new KeyedArrayType;
                $this->applyPath($written, $path, $value);
            }

            if ($target instanceof ArrayType) {
                if ($pathItem instanceof Type) {
                    $target->key = (new Union([$target->key, $pathItem]))->widen();
                }
                $target->value = (new Union([$target->value, $written]))->widen();

                return $target;
            }

            $additional = $target->unsealed;
            $target->unsealed = new ArrayType(
                value: $additional instanceof ArrayType ? TypeHelper::mergeTypes($additional->value, $written) : $written,
                key: $additional instanceof ArrayType ? TypeHelper::mergeTypes($additional->key, $pathItem) : $pathItem,
            );
            $target->isList = $target->isList && $target->unsealed->key instanceof IntegerType;

            if (! $target->items) {
                $target = $target->unsealed->mergeAttributes($target->attributes());
            }

            return $target;
        }

        if ($pathItem === null && count($target->items) === 0) {
            $target = (new ArrayType)->mergeAttributes($target->attributes());

            if ($path) {
                $target->value = new KeyedArrayType;

                $this->applyPath($target->value, $path, $value);
            } else {
                $target->value = $value;
            }

            return $target;
        }

        $targetItem = Arr::first(
            $target->items,
            fn (ArrayItemType_ $t) => $t->key === $pathItem,
        );

        if ($targetItem) {
            if ($path) {
                if (! $targetItem->value instanceof KeyedArrayType && ! $targetItem->value instanceof ArrayType) {
                    return $target;
                }

                $this->applyPath($targetItem->value, $path, $value);
            } else {
                $targetItem->value = $value;
            }
        } else {
            if ($path) {
                $targetItem = new ArrayItemType_(
                    key: $pathItem,
                    value: new KeyedArrayType,
                );
                $target->items[] = $targetItem;

                $this->applyPath($targetItem->value, $path, $value); // @phpstan-ignore argument.type
            } else {
                $target->items[] = new ArrayItemType_(key: $pathItem, value: $value);
            }
        }

        $target->isList = KeyedArrayType::checkIsList($target->items)
            && (! $target->unsealed instanceof ArrayType || $target->unsealed->key instanceof IntegerType);

        return $target;
    }

    /**
     * @return list<string|int|null|Type>
     */
    private function normalizePath(KeyedArrayType $path): array
    {
        $pathItems = array_map(fn (ArrayItemType_ $t) => $t->value, $path->items);

        $normalizedPath = [];
        foreach ($pathItems as $pathItemType) {
            if ($pathItemType instanceof TemplateType && $pathItemType->is) {
                $pathItemType = $pathItemType->is;
            }

            if ($pathItemType instanceof TemplatePlaceholderType) {
                $normalizedPath[] = null;

                continue;
            }

            if ($pathItemType instanceof LiteralString || $pathItemType instanceof LiteralIntegerType) {
                $normalizedPath[] = $pathItemType->getValue();

                continue;
            }

            $normalizedPath[] = $pathItemType;
        }

        return $normalizedPath;
    }
}
