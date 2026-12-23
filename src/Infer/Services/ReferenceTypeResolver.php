<?php

namespace Dedoc\Scramble\Infer\Services;

use Dedoc\Scramble\Infer\AutoResolvingArgumentTypeBag;
use Dedoc\Scramble\Infer\Context;
use Dedoc\Scramble\Infer\Contracts\ArgumentTypeBag;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Extensions\Event\AnyMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\FunctionCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\CallableStringType;
use Dedoc\Scramble\Support\Type\DeferredPropertyFetchType;
use Dedoc\Scramble\Support\Type\FloatType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\RecursiveTemplateSolver;
use Dedoc\Scramble\Support\Type\Reference\CallableCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\ConstFetchReferenceType;
use Dedoc\Scramble\Support\Type\Reference\MethodCall;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\NewCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\PotentialMethodMutatingCallType;
use Dedoc\Scramble\Support\Type\Reference\PropertyAssignReferenceType;
use Dedoc\Scramble\Support\Type\Reference\PropertyFetchReferenceType;
use Dedoc\Scramble\Support\Type\Reference\StaticMethodCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\StaticReference;
use Dedoc\Scramble\Support\Type\SelfType;
use Dedoc\Scramble\Support\Type\TemplatePlaceholderType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeHelper;
use Dedoc\Scramble\Support\Type\TypeTraverser;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;
use Dedoc\Scramble\Support\Type\VoidType;

class ReferenceTypeResolver
{
    public function __construct(
        private Index $index,
    ) {}

    public static function getInstance(): static
    {
        return app(static::class);
    }

    public function resolve(Scope $scope, Type $type): Type
    {
        return $this->resolveInContext($type, CallContext::fromScope($scope)); // @phpstan-ignore staticMethod.deprecated (Scope-based entry point.)
    }

    /** @internal */
    public function resolveInContext(Type $type, CallContext $callContext): Type
    {
        $originalType = $type;

        $resolvedType = RecursionGuard::run(
            $type,
            fn () => (new TypeWalker)->map($type, fn (Type $t) => $this->doResolve($type, $callContext, $t)),
            onInfiniteRecursion: fn () => new UnknownType('really bad self reference'),
        );

        // Type finalization: removing duplicates from union, unpacking array items (inside `replace`), calling resolving extensions.
        return $this->finalizeType($resolvedType, $originalType);
    }

    private function doResolve(Type $type, CallContext $callContext, Type $t): Type
    {
        $resolved = match ($t::class) {
            ConstFetchReferenceType::class => $this->resolveConstFetchReferenceType($t, $callContext),
            MethodCallReferenceType::class => $this->resolveMethodCallReferenceType($t, $callContext),
            StaticMethodCallReferenceType::class => $this->resolveStaticMethodCallReferenceType($t, $callContext),
            CallableCallReferenceType::class => $this->resolveCallableCallReferenceType($t, $callContext),
            NewCallReferenceType::class => $this->resolveNewCallReferenceType($t, $callContext),
            PropertyFetchReferenceType::class => $this->resolvePropertyFetchReferenceType($t, $callContext),
            PropertyAssignReferenceType::class => $this->resolvePropertyAssignReferenceType($t, $callContext),
            PotentialMethodMutatingCallType::class => $this->resolvePotentialMethodMutatingCallType($t, $callContext),
            default => null,
        };

        if (! $resolved) {
            return $t;
        }

        if ($resolved === $type || $resolved === $t) {
            return new UnknownType('self reference');
        }

        return $this->withNullsafeShortCircuitType($t, $callContext, $resolved);
    }

    private function withNullsafeShortCircuitType(Type $original, CallContext $callContext, Type $resolved): Type
    {
        if ($resolved instanceof DeferredPropertyFetchType || ! $this->hasNullsafeShortCircuitType($original, $callContext)) {
            return $resolved;
        }

        return Union::wrap([$resolved, new NullType]);
    }

    private function hasNullsafeShortCircuitType(Type $original, CallContext $callContext): bool
    {
        if ($original instanceof MethodCallReferenceType) {
            if ($original->isNullsafe) {
                return TypeHelper::canContainNull(
                    $this->resolveAndNormalizeCallee($original->callee, $callContext),
                );
            }

            return $this->hasNullsafeShortCircuitType($original->callee, $callContext);
        }

        if ($original instanceof PropertyFetchReferenceType) {
            if ($original->isNullsafe) {
                return TypeHelper::canContainNull(
                    $this->resolveAndNormalizeCallee($original->object, $callContext),
                );
            }

            return $this->hasNullsafeShortCircuitType($original->object, $callContext);
        }

        return false;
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
            && ($calleeType->name === StaticReference::STATIC || $isThis)
            && $callContext->calledClass
        ) {
            return new SelfType($callContext->calledClass->name);
        }

        return $calleeType;
    }

    private function finalizeStatic(Type $type, Type $staticType): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($staticType) {
            if ($t instanceof Generic && $staticType instanceof ObjectType && $t->name === StaticReference::STATIC) {
                $t->name = $staticType->name;

                return $t;
            }

            if ($staticType instanceof Generic && $t instanceof ObjectType && $t->name === StaticReference::SELF) {
                return clone $staticType;
            }

            if ($staticType instanceof ObjectType && $t instanceof ObjectType && $t->name === StaticReference::SELF) {
                $t->name = $staticType->name;

                return $t;
            }

            return $t instanceof ObjectType && $t->name === StaticReference::STATIC ? $staticType : $t;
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

    private function finalizeType(Type $type, Type $originalType): Type
    {
        $attributes = $type->attributes();

        $traverser = new TypeTraverser([
            new KeyedArrayUnpackingTypeVisitor,
            new LateTypeResolvingTypeVisitor,
            new UnionNormalizingTypeVisitor,
            new FunctionReturnTypeSelectingVisitor,
            new ArrayKeysInliningTypeVisitor,
            new ConcatenatedStringInliningTypeVisitor,
        ]);

        $finalized = $traverser->traverse($type)->mergeAttributes($attributes);

        return $finalized->setOriginal($originalType); // @phpstan-ignore method.deprecated
    }

    private function resolveConstFetchReferenceType(ConstFetchReferenceType $type, CallContext $callContext): Type
    {
        $contextualCalleeName = $type->callee;

        if ($contextualCalleeName instanceof StaticReference) {
            $contextualCalleeName = self::resolveContextClassName($contextualCalleeName->keyword, $callContext, $this->index);

            // This can only happen if any of static reserved keyword used in non-class context – hence considering not possible for now.
            if (! $contextualCalleeName) {
                return new UnknownType("Cannot properly analyze [{$type->toString()}] reference type as static keyword used in non-class context, or current class scope has no parent.");
            }
        }

        return (new ConstFetchTypeGetter)($callContext->toScope($this->index), $contextualCalleeName, $type->constName); // @phpstan-ignore method.deprecated
    }

    private function resolveMethodCallReferenceType(MethodCallReferenceType $type, CallContext $callContext): Type
    {
        $calleeType = $this->resolveAndNormalizeCallee($type->callee, $callContext);
        $arguments = new AutoResolvingArgumentTypeBag($type->arguments, $this, $callContext);

        // return $this->operations->callMethod(
        //     $calleeType,
        //     $type->methodName,
        //     $arguments,
        //     $callContext,
        // );

        $calleeAllTypes = $calleeType instanceof Union
            ? $calleeType->types
            : [$calleeType];

        return Union::wrap(array_map(function (Type $calleeType) use ($callContext, $type, $arguments) {
            $calleeType = $this->resolveStaticCalleeForMethodLookup($calleeType, $callContext);

            $classDefinition = $calleeType instanceof ObjectType
                ? $this->index->getClass($calleeType->name)
                : null;

            if ($returnType = Context::getInstance()->extensionsBroker->getAnyMethodReturnType(new AnyMethodCallEvent(
                instance: $calleeType instanceof TemplateType ? ($calleeType->is ?: new MixedType) : $calleeType,
                name: $type->methodName,
                scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
                arguments: $arguments,
                methodDefiningClassName: $classDefinition
                    ? $classDefinition->getMethodDefiningClassName($type->methodName, $this->index)
                    : ($calleeType instanceof ObjectType ? $calleeType->name : null),
            ))) {
                return $this->finalizeStatic($returnType, $calleeType);
            }

            if ($calleeType instanceof MixedType) {
                return new UnknownType;
            }
            if (
                ! $calleeType instanceof ObjectType
                && ! $calleeType instanceof UnknownType
                && ! $calleeType instanceof TemplateType
            ) {
                return new NeverType;
            }
            if (! $calleeType instanceof ObjectType) {
                return new UnknownType;
            }

            if ($returnType = Context::getInstance()->extensionsBroker->getMethodReturnType(new MethodCallEvent(
                instance: $calleeType,
                name: $type->methodName,
                scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
                arguments: $arguments,
                methodDefiningClassName: $classDefinition ? $classDefinition->getMethodDefiningClassName($type->methodName, $this->index) : $calleeType->name,
            ))) {
                return $this->finalizeStatic($returnType, $calleeType);
            }

            if (! $classDefinition) {
                return new UnknownType;
            }

            if (! $methodDefinition = $classDefinition->getMethodDefinition($type->methodName)) {
                return new NeverType;
            }

            $resultingType = $this->getFunctionCallResult($methodDefinition, $arguments, $calleeType);

            if ($calleeType instanceof SelfType) {
                return $resultingType;
            }

            // @todo resolve template type?
            $resultingType = $resultingType instanceof TemplateType
                ? ($resultingType->is ?: new UnknownType)
                : $resultingType;

            return $this->finalizeStatic($resultingType, $calleeType);
        }, $calleeAllTypes));
    }

    private function resolveStaticMethodCallReferenceType(StaticMethodCallReferenceType $type, CallContext $callContext): Type
    {
        if (! $contextualClassName = $this->resolveClassNameOperand($type->callee, $callContext)) {
            return new UnknownType;
        }

        $arguments = new AutoResolvingArgumentTypeBag($type->arguments, $this, $callContext);

        $isForwardingCall = in_array($type->callee, StaticReference::KEYWORDS, true);
        $isStaticCall = ! $isForwardingCall || $callContext->isStatic;

        // Assuming callee here can be only string of known name. Reality is more complex than
        // that, but it is fine for now.

        // Attempting extensions broker before potentially giving up on type inference
        if ($isStaticCall && $returnType = Context::getInstance()->extensionsBroker->getStaticMethodReturnType(new StaticMethodCallEvent(
            callee: $contextualClassName,
            name: $type->methodName,
            scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
            arguments: $arguments,
        ))) {
            return $returnType;
        }

        // Attempting extensions broker before potentially giving up on type inference
        if (! $isStaticCall && $callContext->calledClass) {
            $definingMethodName = ($definingClass = $this->index->getClass($contextualClassName))
                ? $definingClass->getMethodDefiningClassName($type->methodName, $this->index)
                : $contextualClassName;

            $returnType = Context::getInstance()->extensionsBroker->getMethodReturnType(new MethodCallEvent(
                instance: new SelfType($callContext->calledClass->name),
                name: $type->methodName,
                scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
                arguments: $arguments,
                methodDefiningClassName: $definingMethodName,
            ));

            if ($returnType) {
                return $returnType;
            }
        }

        if (! $lookupClass = $this->index->getClass($contextualClassName)) {
            return new UnknownType;
        }

        $calledClass = $isForwardingCall ? ($callContext->calledClass ?? $lookupClass) : $lookupClass;

        $method = $lookupClass
            ->getUnboundMethodDefinition($type->methodName)
            ?->calledOn($calledClass);

        if (! $method) {
            return new NeverType;
        }

        return $this->finalizeStatic(
            $this->getFunctionCallResult($method, $arguments),
            new ObjectType($calledClass->name),
        );
    }

    private function resolveCallableCallReferenceType(CallableCallReferenceType $type, CallContext $callContext): Type
    {
        $callee = $this->resolveAndNormalizeCallee($type->callee, $callContext);
        $arguments = new AutoResolvingArgumentTypeBag($type->arguments, $this, $callContext);

        $calleeAllTypes = $callee instanceof Union
            ? $callee->types
            : [$callee];

        return Union::wrap(array_map(function (Type $callee) use ($callContext, $type, $arguments) {
            /*
             * String can be callable, and object with `__invoke` can be callable as well.
             */
            if (
                $callee instanceof IntegerType
                || $callee instanceof FloatType
                || $callee instanceof BooleanType
            ) {
                return new NeverType;
            }

            if ($callee instanceof CallableStringType) {
                $returnType = Context::getInstance()->extensionsBroker->getFunctionReturnType(new FunctionCallEvent(
                    name: $callee->name,
                    scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
                    arguments: $arguments,
                ));

                if ($returnType) {
                    return $returnType;
                }
            }

            if ($callee instanceof ObjectType) {
                return $this->resolveInContext(
                    new MethodCallReferenceType($callee, '__invoke', $type->arguments),
                    $callContext,
                );
            }

            $calleeType = $callee instanceof CallableStringType
                ? $this->index->getFunctionDefinition($callee->name)
                : $callee;

            if (! $calleeType) {
                return new UnknownType;
            }

            if ($calleeType instanceof FunctionType) { // When resolving into a closure.
                $calleeType = new FunctionLikeDefinition($calleeType);
            }

            // @todo: callee now can be either in index or not, add support for other cases.
            if (! $calleeType instanceof FunctionLikeDefinition) {
                return new UnknownType;
            }

            return $this->getFunctionCallResult($calleeType, $arguments);
        }, $calleeAllTypes));
    }

    private function resolveNewCallReferenceType(NewCallReferenceType $type, CallContext $callContext): Type
    {
        if (! $contextualClassName = $this->resolveClassNameOperand($type->name, $callContext)) {
            return new UnknownType;
        }

        $arguments = new AutoResolvingArgumentTypeBag($type->arguments, $this, $callContext);

        if (! $classDefinition = $this->index->getClass($contextualClassName)) {
            /*
             * Usually in this case we want to return UnknownType. But we certainly know that using `new` will produce
             * an object of a type being created.
             */
            return new ObjectType($contextualClassName);
        }

        $typeBeingConstructed = ! $classDefinition->templateTypes
            ? new ObjectType($contextualClassName)
            : new Generic($contextualClassName, array_map(fn () => new MixedType, $classDefinition->templateTypes));

        if (Context::getInstance()->extensionsBroker->getMethodReturnType(new MethodCallEvent(
            instance: $typeBeingConstructed,
            name: '__construct',
            scope: $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
            arguments: $arguments,
            methodDefiningClassName: $contextualClassName,
        )) instanceof VoidType) {
            return $typeBeingConstructed;
        }

        if (! $classDefinition->templateTypes) {
            return new ObjectType($contextualClassName);
        }

        $propertyDefaultTemplateTypes = (new TemplateTypesSolver)
            ->inferTemplatesFromPropertyDefaults(
                $classDefinition->templateTypes,
                $classDefinition->properties,
            );

        $constructorDefinition = $classDefinition->getMethodDefinition('__construct', $callContext->toScope($this->index)); // @phpstan-ignore method.deprecated

        $templatesMap = (new TemplateTypesSolver)
            ->getClassConstructorContextTemplates(
                $classDefinition,
                $constructorDefinition,
                $arguments,
            )
            ->prepend($propertyDefaultTemplateTypes);

        $resultingTemplatesMap = (new TemplateTypesSolver)
            ->getGenericCreationTemplatesWithDefaults($classDefinition->templateTypes, $templatesMap);

        return $this->applySelfOutType(
            new Generic($classDefinition->name, $resultingTemplatesMap),
            $constructorDefinition?->getSelfOutType(),
            $templatesMap,
        );
    }

    private function resolvePotentialMethodMutatingCallType(PotentialMethodMutatingCallType $type, CallContext $callContext): Type
    {
        // Each state stores one predecessor. Resolve the history from oldest to newest without recursion.
        $callHistory = [];
        $current = $type;

        while ($current instanceof PotentialMethodMutatingCallType) {
            $callHistory[] = $current;
            $current = $current->subject;
        }

        // A method was called on the subject, so a property fetch is resolved now, as it is for any other callee.
        if ($current instanceof PropertyFetchReferenceType && $current->resolveLate) {
            $current = clone $current;
            $current->resolveLate = false;
        }

        $resolvedSubject = $this->resolveInContext($current, $callContext);
        $pendingFinalization = null;

        foreach (array_reverse($callHistory) as $state) {
            foreach ($state->calls as $index => $call) {
                // Only finalize an intermediate result when the next call needs it.
                // The enclosing resolve() finalizes the last result.
                if ($pendingFinalization !== null) {
                    $resolvedSubject = $this->finalizeType($resolvedSubject, $pendingFinalization);
                    $pendingFinalization = null;
                }

                $callee = $this->normalizeResolvedCallee($resolvedSubject);

                if ($this->isMutatingSelfMethod($callee, $call->methodName)) {
                    $mutatedSubject = $this->resolvePotentialMethodMutatingCall($call, $callContext, $callee);

                    if ($mutatedSubject !== $resolvedSubject) {
                        $resolvedSubject = $mutatedSubject;
                        $pendingFinalization = $state;
                    }
                }

                // A different return object ends this expression's effects on the original variable.
                if ($index < count($state->calls) - 1 && ! $this->isSelfReturningMethodCall($callee, $call->methodName)) {
                    break;
                }
            }
        }

        return $resolvedSubject;
    }

    private function resolvePotentialMethodMutatingCall(
        MethodCall $type,
        CallContext $callContext,
        Type $callee,
    ): Type {
        $arguments = new AutoResolvingArgumentTypeBag($type->arguments, $this, $callContext);

        $calleeAllTypes = $callee instanceof Union
            ? $callee->types
            : [$callee];

        return Union::wrap(array_map(function (Type $callee) use ($callContext, $type, $arguments) {
            $callee = $this->resolveStaticCalleeForMethodLookup($callee, $callContext);

            if (! $callee instanceof ObjectType) {
                return $callee;
            }

            if (! $calleeDefinition = $this->index->getClass($callee->name)) {
                return $callee;
            }

            if (! $methodDefinition = $calleeDefinition->getMethodDefinition($type->methodName, $callContext->toScope($this->index))) { // @phpstan-ignore method.deprecated
                return $callee;
            }

            $selfOutType = $methodDefinition->getSelfOutType();
            if (! $selfOutType instanceof Generic) {
                return $callee;
            }

            $classContextTemplates = (new TemplateTypesSolver)->getClassContextTemplates($callee, $calleeDefinition);

            $arguments = $arguments->map(fn (Type $t, string|int $key) => (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
                $t,
                $key,
                $methodDefinition,
                $classContextTemplates,
            ));

            $arguments = $arguments->map(fn (Type $argType) => $this->finalizeSelfForCallableArguments($argType, $callee));

            $templatesMap = (new TemplateTypesSolver)
                ->getFunctionContextTemplates($methodDefinition, $arguments)
                ->prepend($classContextTemplates);

            return $this->applySelfOutType(
                $callee,
                $selfOutType,
                $templatesMap,
            );
        }, $calleeAllTypes));
    }

    private function isMutatingSelfMethod(Type $type, string $methodName): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        if ($members === []) {
            return false;
        }

        foreach ($members as $member) {
            if (! $member instanceof ObjectType) {
                return false;
            }

            if (! $method = $this->index->getClass($member->name)?->getMethodDefinition($methodName)) {
                return false;
            }

            // A stored self-out counts only when it writes a real template. `self<_>` is a
            // placeholder for normal argument handling, and building one from source walks
            // every $this call, so do that only for a self return or a void/unknown return.
            if ($this->selfOutDefinesTemplates($method->selfOutType ?? null) || $this->isSelfReturningMethod($method->getReturnType())) {
                continue;
            }

            if (! $this->returnTypeMayDefineSelfOut($method->getReturnType()) || ! $this->selfOutDefinesTemplates($method->getSelfOutType())) {
                return false;
            }
        }

        return true;
    }

    private function isSelfReturningMethodCall(Type $type, string $methodName): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        if ($members === []) {
            return false;
        }

        foreach ($members as $member) {
            if (! $member instanceof ObjectType) {
                return false;
            }

            if (! $method = $this->index->getClass($member->name)?->getMethodDefinition($methodName)) {
                return false;
            }

            if (! $this->isSelfReturningMethod($method->getReturnType())) {
                return false;
            }
        }

        return true;
    }

    private function isSelfReturningMethod(Type $type): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        foreach ($members as $member) {
            if ($member instanceof SelfType) {
                continue;
            }

            if (! $member instanceof ObjectType) { // PHPDoc `$this`
                return false;
            }

            if (! in_array($member->name, [
                StaticReference::SELF,
                StaticReference::STATIC,
            ], true)) {
                return false;
            }
        }

        return true;
    }

    private function selfOutDefinesTemplates(?Type $selfOut): bool
    {
        if (! $selfOut instanceof Generic) {
            return false;
        }

        foreach ($selfOut->templateTypes as $part) {
            if (! $part instanceof TemplatePlaceholderType) {
                return true;
            }
        }

        return false;
    }

    private function returnTypeMayDefineSelfOut(Type $type): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        if ($members === []) {
            return true;
        }

        foreach ($members as $member) {
            if (
                $member instanceof UnknownType
                || $member instanceof VoidType
                || $member instanceof NeverType
                || $member instanceof MixedType
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function resolvePropertyFetchReferenceType(PropertyFetchReferenceType $type, CallContext $callContext): Type
    {
        if ($type->resolveLate && $type->object instanceof TemplateType) {
            return new DeferredPropertyFetchType(
                $type->object,
                $type->propertyName,
                $callContext->toScope($this->index), // @phpstan-ignore method.deprecated
                $type->isNullsafe,
                fallback: $type->object->is
                    ? $this->resolveInContext(new PropertyFetchReferenceType($type->object->is, $type->propertyName, $type->isNullsafe), $callContext)
                    : null,
            );
        }

        $objectType = $this->resolveAndNormalizeCallee($type->object, $callContext);
        $mayBeUndefinedInCoalesce = TypeHelper::mayBeUndefinedInCoalesce($objectType);
        $objectAllTypes = $objectType instanceof Union
            ? $objectType->types
            : [$objectType];

        $propertyType = Union::wrap(array_map(function (Type $objectType) use ($callContext, $type, &$mayBeUndefinedInCoalesce) {
            $objectType = $this->resolveStaticCalleeForMethodLookup($objectType, $callContext);

            if ($objectType instanceof MixedType) {
                return new UnknownType;
            }
            if (
                ! $objectType instanceof ObjectType
                && ! $objectType instanceof UnknownType
                && ! $objectType instanceof TemplateType
            ) {
                $mayBeUndefinedInCoalesce = true;

                return new NeverType;
            }
            if (! $objectType instanceof ObjectType) {
                return new UnknownType;
            }

            $propertyType = $objectType->getPropertyType($type->propertyName, $callContext->toScope($this->index)); // @phpstan-ignore method.deprecated

            if ($objectType instanceof SelfType) {
                return $propertyType;
            }

            // @todo resolve template type?
            return $propertyType instanceof TemplateType
                ? ($propertyType->is ?: new UnknownType)
                : $propertyType;
        }, $objectAllTypes));

        return $mayBeUndefinedInCoalesce
            ? TypeHelper::markMayBeUndefinedInCoalesce($propertyType)
            : $propertyType;
    }

    private function resolvePropertyAssignReferenceType(PropertyAssignReferenceType $type, CallContext $callContext): Type
    {
        $objectType = $this->resolveInContext($type->object, $callContext);

        if (! $objectType instanceof ObjectType) {
            return $objectType;
        }

        $assignedType = $this->resolveInContext($type->value, $callContext);

        $result = $objectType->withAssignedPropertyType($type->propertyName, $assignedType);

        if (! $result instanceof Generic) {
            return $result;
        }

        if (! $classDefinition = $this->index->getClass($result->name)) {
            return $result;
        }

        if (! $propertyDefinition = $classDefinition->getPropertyDefinition($type->propertyName)) {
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

            if ($inferred = (new RecursiveTemplateSolver)->solve($declaredPropertyType, $assignedType, $classTemplate)) {
                $result->templateTypes[$index] = $inferred;
            }
        }

        return $result;
    }

    /**
     * Prepares the type of the value a method will be called on or a property will be fetched on. This includes
     * resolving the reference type and using the lower bound of if the callee is a template type.
     */
    private function resolveAndNormalizeCallee(Type $callee, CallContext $callContext): Type
    {
        if ($callee instanceof PropertyFetchReferenceType && $callee->resolveLate) {
            $callee = clone $callee;
            $callee->resolveLate = false;
        }

        return $this->normalizeResolvedCallee($this->resolveInContext($callee, $callContext));
    }

    private function normalizeResolvedCallee(Type $resolved): Type
    {
        if ($resolved instanceof TemplateType && $resolved->is) {
            return $resolved->is;
        }

        return $resolved;
    }

    /**
     * Resolves the name of the type for static context (when creating new objects and calling static methods):
     * For example: new static/new Object/static::X/Object::X/('Object')::X
     */
    private function resolveClassNameOperand(Type|string $type, CallContext $callContext): ?string
    {
        if ($type instanceof Type) {
            $resolvedNameType = $this->resolveInContext($type, $callContext);

            if ($resolvedNameType instanceof LiteralStringType) {
                return $resolvedNameType->value;
            }

            return null;
        }

        return self::resolveContextClassName($type, $callContext, $this->index);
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
            if ($returnType instanceof ObjectType && $returnType->name === StaticReference::SELF) {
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

        if ($returnType instanceof ObjectType && $selfOutType instanceof Generic) {
            $returnType = $this->applySelfOutType($returnType, $selfOutType, $templatesMap);
        }

        // void (unresolved) template types that are still present in the type, as this is probably an error
        // @todo maybe better way to handle? just replacing to unknown (even taking is into account breaks a LOT, these templates will probably make sense later)

        return $returnType;
    }

    public static function resolveClassName(Scope $scope, string $name): ?string
    {
        return self::resolveContextClassName($name, CallContext::fromScope($scope), $scope->index); // @phpstan-ignore staticMethod.deprecated (Scope-based entry point.)
    }

    private static function resolveContextClassName(string $name, CallContext $callContext, Index $index): ?string
    {
        if (! in_array($name, StaticReference::KEYWORDS)) {
            return $name;
        }

        return match ($name) {
            StaticReference::SELF => $callContext->definingClassName,
            StaticReference::STATIC => $callContext->calledClass?->name,
            StaticReference::PARENT => ($definingClassName = $callContext->definingClassName)
                ? $index->getClass($definingClassName)?->parentFqn
                : null,
        };
    }
}
