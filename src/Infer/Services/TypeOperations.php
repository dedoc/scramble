<?php

namespace Dedoc\Scramble\Infer\Services;

use Dedoc\Scramble\Infer\Contracts\ArgumentTypeBag;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Extensions\Event\AnyMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\FunctionCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\ExtensionsBroker;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\UnresolvableArgumentTypeBag;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\CallableStringType;
use Dedoc\Scramble\Support\Type\FloatType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\RecursiveTemplateSolver;
use Dedoc\Scramble\Support\Type\Reference\StaticReference;
use Dedoc\Scramble\Support\Type\SelfType;
use Dedoc\Scramble\Support\Type\TemplatePlaceholderType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeHelper;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;
use Dedoc\Scramble\Support\Type\VoidType;

class TypeOperations
{
    public function __construct(
        private Index $index,
        private ExtensionsBroker $extensionsBroker,
    ) {}

    /**
     * @param  ArgumentTypeBag|array<array-key, Type>  $arguments
     */
    public function callMethod(
        Type $receiver,
        string $methodName,
        ArgumentTypeBag|array $arguments = [],
        CallContext $callContext = new CallContext,
    ): Type {
        $arguments = $this->normalizeArguments($arguments);

        return $this->distribute($receiver, function (Type $receiver) use ($callContext, $methodName, $arguments) {
            $receiver = $this->resolveStaticCalleeForMethodLookup($receiver, $callContext);

            if ($returnType = $this->extensionsBroker->getAnyMethodReturnType($this->anyMethodCallEvent(
                receiver: $receiver,
                name: $methodName,
                arguments: $arguments,
                callContext: $callContext,
            ))) {
                return $this->finalizeStatic($returnType, $receiver);
            }

            if (! $receiver instanceof ObjectType) {
                return match (true) {
                    $receiver instanceof MixedType,
                    $receiver instanceof UnknownType => new UnknownType,
                    default => new NeverType,
                };
            }

            if ($returnType = $this->extensionsBroker->getMethodReturnType($this->methodCallEvent(
                receiver: $receiver,
                name: $methodName,
                arguments: $arguments,
                callContext: $callContext,
            ))) {
                return $this->finalizeStatic($returnType, $receiver);
            }

            if (! $classDefinition = $this->index->getClass($receiver->name)) {
                return new UnknownType;
            }

            if (! $methodDefinition = $classDefinition->getMethod($methodName)) {
                return new NeverType;
            }

            $resultingType = $this->getFunctionCallResult($methodDefinition, $arguments, $receiver);

            if ($receiver instanceof SelfType) {
                return $resultingType;
            }

            return $this->finalizeStatic($resultingType, $receiver);
        });
    }

    /**
     * @param  ArgumentTypeBag|array<array-key, Type>  $arguments
     */
    public function callStaticMethod(
        Type|string $className,
        string $methodName,
        ArgumentTypeBag|array $arguments = [],
        CallContext $callContext = new CallContext,
    ): Type {
        $arguments = $this->normalizeArguments($arguments);

        $isForwardingCall = in_array($className, StaticReference::KEYWORDS, true);
        $thisAvailable = ! $callContext->isStatic && $callContext->calledClass !== null;

        if (! $className = $this->resolveClassNameOperand($className, $callContext)) {
            return new UnknownType;
        }

        $definingClass = $this->index->getClass($className);
        $calledClass = $isForwardingCall
            ? ($callContext->calledClass ?? $definingClass)
            : $definingClass;

        // TODO: This may trigger AST analysis, and that MAY not be needed if extension will decide and return a result
        $targetMethod = $definingClass
            ?->getUnboundMethodDefinition($methodName)
            ?->calledOn($calledClass);

        $isMethodCall = $isForwardingCall
            && $thisAvailable
            && ! ($targetMethod?->isStatic ?? false);

        $extensionReturnType = $isMethodCall
            ? $this->extensionsBroker->getMethodReturnType($this->methodCallEvent(
                receiver: new SelfType($callContext->calledClass->name),
                name: $methodName,
                arguments: $arguments,
                callContext: $callContext,
                methodDefiningClassName: $targetMethod?->definingClassName ?? $className,
            ))
            : $this->extensionsBroker->getStaticMethodReturnType($this->staticMethodCallEvent(
                callee: $className,
                name: $methodName,
                arguments: $arguments,
                callContext: $callContext,
            ));

        if ($extensionReturnType) {
            return $extensionReturnType;
        }

        if (! $definingClass) {
            return new UnknownType;
        }

        if (! $targetMethod) {
            return new NeverType;
        }

        return $this->finalizeStatic(
            $this->getFunctionCallResult($targetMethod, $arguments),
            new ObjectType($calledClass->name),
        );
    }

    /**
     * @param  ArgumentTypeBag|array<array-key, Type>  $arguments
     */
    public function callCallable(
        Type $callee,
        ArgumentTypeBag|array $arguments = [],
        CallContext $callContext = new CallContext,
    ): Type {
        $arguments = $this->normalizeArguments($arguments);

        return $this->distribute($callee, function (Type $callee) use ($callContext, $arguments) {
            if ($callee instanceof ObjectType) {
                return $this->callMethod($callee, '__invoke', $arguments, $callContext);
            }

            if ($callee instanceof FunctionType) {
                return $this->getFunctionCallResult(new FunctionLikeDefinition($callee), $arguments);
            }

            if ($callee instanceof CallableStringType) {
                if ($returnType = $this->extensionsBroker->getFunctionReturnType($this->functionCallEvent(
                    name: $callee->name,
                    arguments: $arguments,
                    callContext: $callContext,
                ))) {
                    return $returnType;
                }

                return ($definition = $this->index->getFunctionDefinition($callee->name))
                    ? $this->getFunctionCallResult($definition, $arguments)
                    : new UnknownType;
            }

            return match (true) {
                $callee instanceof IntegerType,
                $callee instanceof FloatType,
                $callee instanceof BooleanType => new NeverType,
                default => new UnknownType,
            };
        });
    }

    /**
     * @param  ArgumentTypeBag|array<array-key, Type>  $arguments
     */
    public function instantiate(
        Type|string $className,
        ArgumentTypeBag|array $arguments = [],
        CallContext $callContext = new CallContext,
    ): Type {
        if (! $className = $this->resolveClassNameOperand($className, $callContext)) {
            return new UnknownType;
        }

        if (! $classDefinition = $this->index->getClass($className)) {
            /*
             * Usually in this case we want to return UnknownType. But we certainly know that using `new` will produce
             * an object of a type being created.
             */
            return new ObjectType($className);
        }

        $arguments = $this->normalizeArguments($arguments);

        $typeBeingConstructed = ! $classDefinition->templateTypes
            ? new ObjectType($className)
            : new Generic($className, array_map(fn () => new MixedType, $classDefinition->templateTypes));

        $constructorHandled = $this->extensionsBroker->getMethodReturnType($this->methodCallEvent(
            receiver: $typeBeingConstructed,
            name: '__construct',
            arguments: $arguments,
            callContext: $callContext,
            methodDefiningClassName: $className,
        )) instanceof VoidType;

        if ($constructorHandled || ! $classDefinition->templateTypes) {
            return $typeBeingConstructed;
        }

        $solver = new TemplateTypesSolver;

        $propertyDefaultTemplateTypes = $solver
            ->inferTemplatesFromPropertyDefaults(
                $classDefinition->templateTypes,
                $classDefinition->properties,
            );

        $constructorDefinition = $classDefinition->getMethod('__construct');

        $templatesMap = $solver
            ->getClassConstructorContextTemplates(
                $classDefinition,
                $constructorDefinition,
                $arguments,
            )
            ->prepend($propertyDefaultTemplateTypes);

        $resultingTemplatesMap = $solver
            ->getGenericCreationTemplatesWithDefaults($classDefinition->templateTypes, $templatesMap);

        return $this->applySelfOutType(
            new Generic($classDefinition->name, $resultingTemplatesMap),
            $constructorDefinition?->getSelfOutType(),
            $templatesMap,
        );
    }

    /**
     * @param  ArgumentTypeBag|array<array-key, Type>  $arguments
     */
    public function receiverAfterMethodCall(
        Type $receiver,
        string $methodName,
        ArgumentTypeBag|array $arguments = [],
        CallContext $callContext = new CallContext,
    ): Type {
        $arguments = $this->normalizeArguments($arguments);

        return $this->distribute($receiver, function (Type $receiver) use ($callContext, $methodName, $arguments) {
            $receiver = $this->resolveStaticCalleeForMethodLookup($receiver, $callContext);

            if (! $receiver instanceof ObjectType) {
                return $receiver;
            }

            if (! $classDefinition = $this->index->getClass($receiver->name)) {
                return $receiver;
            }

            if (! $methodDefinition = $classDefinition->getMethod($methodName)) {
                return $receiver;
            }

            $selfOutType = $methodDefinition->getSelfOutType();
            if (! $selfOutType instanceof Generic) {
                return $receiver;
            }

            $classContextTemplates = (new TemplateTypesSolver)->getClassContextTemplates($receiver, $classDefinition);

            $arguments = $arguments->map(fn (Type $t, string|int $key) => (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
                $t,
                $key,
                $methodDefinition,
                $classContextTemplates,
            ));

            $arguments = $arguments->map(fn (Type $argType) => $this->finalizeSelfForCallableArguments($argType, $receiver));

            $templatesMap = (new TemplateTypesSolver)
                ->getFunctionContextTemplates($methodDefinition, $arguments)
                ->prepend($classContextTemplates);

            return $this->applySelfOutType(
                $receiver,
                $selfOutType,
                $templatesMap,
            );
        });
    }

    public function fetchConstant(
        string $className,
        string $constantName,
        CallContext $callContext = new CallContext,
    ): Type {
        $resolvedClassName = $this->resolveContextClassName($className, $callContext);

        if (! $resolvedClassName) {
            return new UnknownType("Cannot properly analyze [(#{$className})::{$constantName}] reference type as static keyword used in non-class context, or current class scope has no parent.");
        }

        return (new ConstFetchTypeGetter)($resolvedClassName, $constantName);
    }

    public function receiverAfterPropertyAssignment(
        Type $receiver,
        string $propertyName,
        Type $value,
    ): Type {
        if (! $receiver instanceof ObjectType) {
            return $receiver;
        }

        $result = $receiver->withAssignedPropertyType($propertyName, $value);

        if (! $result instanceof Generic) {
            return $result;
        }

        if (! $classDefinition = $this->index->getClass($result->name)) {
            return $result;
        }

        if (! $propertyDefinition = $classDefinition->getPropertyDefinition($propertyName)) {
            return $result;
        }

        if (! $declaredPropertyType = $propertyDefinition->type) {
            return $result;
        }

        $propertyTemplates = (new TypeWalker)->findAll($declaredPropertyType, fn (Type $t) => $t instanceof TemplateType);
        foreach ($classDefinition->templateTypes as $index => $classTemplate) {
            if (! in_array($classTemplate, $propertyTemplates, strict: true)) {
                continue;
            }

            if ($inferred = (new RecursiveTemplateSolver)->solve($declaredPropertyType, $value, $classTemplate)) {
                $result->templateTypes[$index] = $inferred;
            }
        }

        return $result;
    }

    public function fetchProperty(
        Type $receiver,
        string $propertyName,
        CallContext $callContext = new CallContext,
    ): Type {
        if ($receiver instanceof TemplateType && $receiver->is) {
            $receiver = $receiver->is;
        }

        $mayBeUndefinedInCoalesce = TypeHelper::mayBeUndefinedInCoalesce($receiver);
        $receiverTypes = $receiver instanceof Union
            ? $receiver->types
            : [$receiver];

        $propertyType = Union::wrap(array_map(function (Type $receiver) use ($callContext, $propertyName, &$mayBeUndefinedInCoalesce) {
            $receiver = $this->resolveStaticCalleeForMethodLookup($receiver, $callContext);

            if ($receiver instanceof MixedType) {
                return new UnknownType;
            }
            if (
                ! $receiver instanceof ObjectType
                && ! $receiver instanceof UnknownType
                && ! $receiver instanceof TemplateType
            ) {
                $mayBeUndefinedInCoalesce = true;

                return new NeverType;
            }
            if (! $receiver instanceof ObjectType) {
                return new UnknownType;
            }

            $propertyType = $receiver->getPropertyType($propertyName, $callContext->toScope($this->index)); // @phpstan-ignore method.deprecated

            if ($receiver instanceof SelfType) {
                return $propertyType;
            }

            // @todo remove unwrapping template type
            // Keep unwrapping property templates so later substitution cannot erase their declared bounds.
            // Preserving them requires bound-aware substitution and reliable deferred type resolution.
            return $propertyType instanceof TemplateType
                ? ($propertyType->is ?: new MixedType)
                : $propertyType;
        }, $receiverTypes));

        return $mayBeUndefinedInCoalesce
            ? TypeHelper::markMayBeUndefinedInCoalesce($propertyType)
            : $propertyType;
    }

    private function resolveClassNameOperand(Type|string $className, CallContext $callContext): ?string
    {
        if ($className instanceof Type) {
            return $className instanceof LiteralStringType ? $className->value : null;
        }

        return $this->resolveContextClassName($className, $callContext);
    }

    private function resolveContextClassName(string $className, CallContext $callContext): ?string
    {
        return match ($className) {
            StaticReference::SELF => $callContext->definingClassName,
            StaticReference::STATIC => $callContext->calledClass?->name,
            StaticReference::PARENT => $callContext->definingClassName
                ? $this->index->getClass($callContext->definingClassName)?->parentFqn
                : null,
            default => $className,
        };
    }

    private function anyMethodCallEvent(Type $receiver, string $name, ArgumentTypeBag $arguments, CallContext $callContext): AnyMethodCallEvent
    {
        $classDefinition = $receiver instanceof ObjectType ? $this->index->getClass($receiver->name) : null;

        return new AnyMethodCallEvent(
            instance: $receiver instanceof TemplateType ? ($receiver->is ?: new MixedType) : $receiver,
            name: $name,
            arguments: $arguments,
            index: $this->index,
            context: $callContext,
            methodDefiningClassName: $classDefinition
                ? $classDefinition->getMethodDefiningClassName($name, $this->index)
                : ($receiver instanceof ObjectType ? $receiver->name : null),
        );
    }

    private function methodCallEvent(ObjectType $receiver, string $name, ArgumentTypeBag $arguments, CallContext $callContext, ?string $methodDefiningClassName = null): MethodCallEvent
    {
        $methodDefiningClassName = $methodDefiningClassName
            ?? $this->index->getClass($receiver->name)?->getMethodDefiningClassName($name, $this->index)
            ?? $receiver->name;

        return new MethodCallEvent(
            instance: $receiver,
            name: $name,
            arguments: $arguments,
            index: $this->index,
            context: $callContext,
            methodDefiningClassName: $methodDefiningClassName,
        );
    }

    private function staticMethodCallEvent(string $callee, string $name, ArgumentTypeBag $arguments, CallContext $callContext): StaticMethodCallEvent
    {
        return new StaticMethodCallEvent(
            callee: $callee,
            name: $name,
            arguments: $arguments,
            index: $this->index,
            context: $callContext,
        );
    }

    private function functionCallEvent(string $name, ArgumentTypeBag $arguments, CallContext $callContext): FunctionCallEvent
    {
        return new FunctionCallEvent(
            name: $name,
            arguments: $arguments,
            index: $this->index,
            context: $callContext,
        );
    }

    private function normalizeArguments(ArgumentTypeBag|array $arguments): ArgumentTypeBag
    {
        return $arguments instanceof ArgumentTypeBag
            ? $arguments
            : new UnresolvableArgumentTypeBag($arguments);
    }

    private function distribute(Type $type, callable $callback): Type
    {
        if ($type instanceof TemplateType) {
            return $this->distribute($type->is ?? new MixedType, $callback);
        }

        if ($type instanceof Union) {
            return Union::wrap(array_map(fn (Type $member) => $this->distribute($member, $callback), $type->types));
        }

        return $callback($type);
    }

    /**
     * When a parent method returns `static`, chained calls on that value must still resolve
     * methods on the current class (late static binding), without widening the return type.
     */
    private function resolveStaticCalleeForMethodLookup(Type $calleeType, CallContext $callContext): Type
    {
        // A forwarded parent method still dispatches $this on the child.
        $isThis = $calleeType instanceof SelfType && $calleeType->name === $callContext->definingClassName;

        if (
            $calleeType instanceof ObjectType
            && ($calleeType->name === 'static' || $isThis)
            && $callContext->calledClass
        ) {
            return new SelfType($callContext->calledClass->name);
        }

        return $calleeType;
    }

    private function finalizeStatic(Type $type, Type $staticType): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($staticType) {
            if ($t instanceof Generic && $staticType instanceof ObjectType && $t->name === 'static') {
                $t->name = $staticType->name;

                return $t;
            }

            if ($staticType instanceof Generic && $t instanceof ObjectType && $t->name === 'self') {
                return clone $staticType;
            }

            if ($staticType instanceof ObjectType && $t instanceof ObjectType && $t->name === 'self') {
                $t->name = $staticType->name;

                return $t;
            }

            return $t instanceof ObjectType && $t->name === 'static' ? $staticType : $t;
        });
    }

    private function finalizeSelf(Type $type, Type $concreteSelfType): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($concreteSelfType) {
            return $t instanceof SelfType ? $concreteSelfType : $t;
        });
    }

    /**
     * Replaces `SelfType` to `$calledOnType` only if it is coming from PHPDoc annotation (empty name). For now this
     * happens only when argument type is augmented by {@see TemplateTypesSolver::addContextTypesToTypelessParametersOfCallableArgument}.
     */
    private function finalizeSelfForCallableArguments(Type $type, Type $calledOnType): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($calledOnType) {
            if (! $t instanceof SelfType || $t->name !== '') {
                return $t;
            }

            return $calledOnType;
        });
    }

    private function applySelfOutType(ObjectType $mutatingType, ?Type $selfOutType, TemplatesMap $inferredTemplates): ObjectType
    {
        if (! $selfOutType instanceof Generic) {
            return $mutatingType;
        }

        if ($selfOutType->name === 'self') {
            if (! $mutatingType instanceof Generic) {
                return $mutatingType;
            }

            $resultingTemplatesMap = $mutatingType->templateTypes;

            foreach ($selfOutType->templateTypes as $index => $genericSelfOutTypePart) {
                if ($genericSelfOutTypePart instanceof TemplatePlaceholderType) {
                    continue;
                }

                $resultingTemplatesMap[$index] = (new TypeWalker)->map(
                    $genericSelfOutTypePart,
                    fn ($t) => $t instanceof TemplateType ? $inferredTemplates->get($t->name, $t) : $t,
                );
            }

            return tap(clone $mutatingType, fn (Generic $t) => $t->templateTypes = $resultingTemplatesMap);
        }

        $mapped = (new TypeWalker)->map(
            $selfOutType->clone(),
            fn ($t) => $t instanceof TemplateType ? $inferredTemplates->get($t->name, $t) : $t,
        );

        $result = $this->finalizeSelf($mapped, $mutatingType);

        return $result instanceof ObjectType ? $result : $mutatingType;
    }

    private function getFunctionCallResult(
        FunctionLikeDefinition $callee,
        ArgumentTypeBag $arguments,
        /* When this is a handling for method call */
        ObjectType|SelfType|null $calledOnType = null,
    ): Type {
        $classDefinition = $calledOnType instanceof ObjectType ? $this->index->getClass($calledOnType->name) : null;

        $classContextTemplates = $calledOnType && $classDefinition
            ? (new TemplateTypesSolver)->getClassContextTemplates($calledOnType, $classDefinition)
            : [];

        $arguments = $arguments
            ->map(fn ($t, $nameOrPosition) => (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
                $t,
                $nameOrPosition,
                $callee,
                $classContextTemplates,
            ));

        $returnType = $callee->getReturnType();
        $isReturningThis = $returnType instanceof SelfType;

        /*
         * Return type: PhpDoc `self` / `$this` placeholders bind to the method receiver (`$calledOnType`).
         * Arguments: same for PhpDoc placeholders (`SelfType` with empty name); expression-inferred `$this`
         * already uses `SelfType` with the lexical class name and must not be overwritten by the receiver.
         */
        if ($calledOnType) {
            $returnType = $this->finalizeSelf($returnType, $calledOnType);

            /*
             * Native `self` is ObjectType('self'), not SelfType. Bind only the top-level return token
             * to the receiver so self-out can specialize that Generic. Walking nested `self`/`static`
             * would rewrite collection templates and late-static returns.
             */
            if ($returnType instanceof ObjectType && $returnType->name === 'self') {
                $returnType = $calledOnType instanceof Generic
                    ? clone $calledOnType
                    : $calledOnType;
            }

            $arguments = $arguments->map(fn ($argType) => $this->finalizeSelfForCallableArguments($argType, $calledOnType));
        }

        $templatesMap = (new TemplateTypesSolver)
            ->getFunctionContextTemplates($callee, $arguments)
            ->prepend($classContextTemplates);

        $returnType = (new TypeWalker)->map(
            $returnType,
            fn (Type $t) => $t instanceof TemplateType ? $templatesMap->get($t->name, $t) : $t,
        );

        // AST self-out named `self` is a no-op unless the return type is a Generic. Building it
        // analyzes every $this->method() in the callee. Shallow self-outs (load, with, …) are
        // already stored on the definition and can replace a non-generic return.
        $selfOutType = $callee->selfOutType ?? null;
        if (! $selfOutType instanceof Generic && $returnType instanceof Generic) {
            $selfOutType = $callee->getSelfOutType();
        }

        if ($isReturningThis && $returnType instanceof ObjectType && $selfOutType instanceof Generic) {
            $returnType = $this->applySelfOutType($returnType, $selfOutType, $templatesMap);
        }

        // void (unresolved) template types that are still present in the type, as this is probably an error
        // @todo maybe better way to handle? just replacing to unknown (even taking is into account breaks a LOT, these templates will probably make sense later)

        return $returnType;
    }
}
