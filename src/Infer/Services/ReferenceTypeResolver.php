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
        $originalType = $type;

        $resolvedType = RecursionGuard::run(
            $type,
            fn () => (new TypeWalker)->map($type, fn (Type $t) => $this->doResolve($t, $type, $scope)),
            onInfiniteRecursion: fn () => new UnknownType('really bad self reference'),
        );

        // Type finalization: removing duplicates from union, unpacking array items (inside `replace`), calling resolving extensions.
        return $this->finalizeType($resolvedType, $originalType);
    }

    private function doResolve(Type $t, Type $type, Scope $scope): Type
    {
        $resolved = match ($t::class) {
            ConstFetchReferenceType::class => $this->resolveConstFetchReferenceType($scope, $t),
            MethodCallReferenceType::class => $this->resolveMethodCallReferenceType($scope, $t),
            StaticMethodCallReferenceType::class => $this->resolveStaticMethodCallReferenceType($scope, $t),
            CallableCallReferenceType::class => $this->resolveCallableCallReferenceType($scope, $t),
            NewCallReferenceType::class => $this->resolveNewCallReferenceType($scope, $t),
            PropertyFetchReferenceType::class => $this->resolvePropertyFetchReferenceType($scope, $t),
            PropertyAssignReferenceType::class => $this->resolvePropertyAssignReferenceType($scope, $t),
            PotentialMethodMutatingCallType::class => $this->resolvePotentialMethodMutatingCallType($scope, $t),
            default => null,
        };

        if (! $resolved) {
            return $t;
        }

        if ($resolved === $type || $resolved === $t) {
            return new UnknownType('self reference');
        }

        return $this->withNullsafeShortCircuitType($t, $resolved, $scope);
    }

    private function withNullsafeShortCircuitType(Type $original, Type $resolved, Scope $scope): Type
    {
        if ($resolved instanceof DeferredPropertyFetchType || ! $this->hasNullsafeShortCircuitType($original, $scope)) {
            return $resolved;
        }

        return Union::wrap([$resolved, new NullType]);
    }

    private function hasNullsafeShortCircuitType(Type $original, Scope $scope): bool
    {
        if ($original instanceof MethodCallReferenceType) {
            if ($original->isNullsafe) {
                return TypeHelper::canContainNull(
                    $this->resolveAndNormalizeCallee($scope, $original->callee),
                );
            }

            return $this->hasNullsafeShortCircuitType($original->callee, $scope);
        }

        if ($original instanceof PropertyFetchReferenceType) {
            if ($original->isNullsafe) {
                return TypeHelper::canContainNull(
                    $this->resolveAndNormalizeCallee($scope, $original->object),
                );
            }

            return $this->hasNullsafeShortCircuitType($original->object, $scope);
        }

        return false;
    }

    /**
     * When a parent method returns `static`, chained calls on that value must still resolve
     * methods on the current class (late static binding), without widening the return type.
     */
    private function resolveStaticCalleeForMethodLookup(Scope $scope, Type $calleeType): Type
    {
        if (
            $calleeType instanceof ObjectType
            && $calleeType->name === StaticReference::STATIC
            && $scope->context->classDefinition
        ) {
            return new SelfType($scope->context->classDefinition->name);
        }

        return $calleeType;
    }

    private function finalizeStatic(Type $type, Type $staticType): Type
    {
        return (new TypeWalker)->map($type, function (Type $t) use ($staticType) {
            if ($t instanceof Generic && $staticType instanceof ObjectType && $t->name === StaticReference::STATIC) {
                return tap(clone $t, fn (Generic $cloned) => $cloned->name = $staticType->name);
            }

            if ($staticType instanceof Generic && $t instanceof ObjectType && $t->name === StaticReference::SELF) {
                return clone $staticType;
            }

            if ($staticType instanceof ObjectType && $t instanceof ObjectType && $t->name === StaticReference::SELF) {
                return tap(clone $t, fn (ObjectType $cloned) => $cloned->name = $staticType->name);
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

        return $traverser
            ->traverse($type)
            ->mergeAttributes($attributes)
            ->setOriginal($originalType); // @phpstan-ignore method.deprecated
    }

    private function resolveConstFetchReferenceType(Scope $scope, ConstFetchReferenceType $type): Type
    {
        $contextualCalleeName = $type->callee;

        if ($contextualCalleeName instanceof StaticReference) {
            $contextualCalleeName = static::resolveClassName($scope, $contextualCalleeName->keyword);

            // This can only happen if any of static reserved keyword used in non-class context – hence considering not possible for now.
            if (! $contextualCalleeName) {
                return new UnknownType("Cannot properly analyze [{$type->toString()}] reference type as static keyword used in non-class context, or current class scope has no parent.");
            }
        }

        return (new ConstFetchTypeGetter)($scope, $contextualCalleeName, $type->constName);
    }

    private function resolveMethodCallReferenceType(Scope $scope, MethodCallReferenceType $type): Type
    {
        $calleeType = $this->resolveAndNormalizeCallee($scope, $type->callee);
        $arguments = new AutoResolvingArgumentTypeBag($scope, $type->arguments);

        $calleeAllTypes = $calleeType instanceof Union
            ? $calleeType->types
            : [$calleeType];

        return Union::wrap(array_map(function (Type $calleeType) use ($scope, $type, $arguments) {
            $calleeType = $this->resolveStaticCalleeForMethodLookup($scope, $calleeType);

            $classDefinition = $calleeType instanceof ObjectType
                ? $this->index->getClass($calleeType->name)
                : null;

            if ($returnType = Context::getInstance()->extensionsBroker->getAnyMethodReturnType(new AnyMethodCallEvent(
                instance: $calleeType instanceof TemplateType ? ($calleeType->is ?: new MixedType) : $calleeType,
                name: $type->methodName,
                scope: $scope,
                arguments: $arguments,
                methodDefiningClassName: $classDefinition
                    ? $classDefinition->getMethodDefiningClassName($type->methodName, $scope->index)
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
                scope: $scope,
                arguments: $arguments,
                methodDefiningClassName: $classDefinition ? $classDefinition->getMethodDefiningClassName($type->methodName, $scope->index) : $calleeType->name,
            ))) {
                return $this->finalizeStatic($returnType, $calleeType);
            }

            if (! $classDefinition) {
                return new UnknownType;
            }

            if (! $methodDefinition = $calleeType->getMethodDefinition($type->methodName, $scope)) {
                return new NeverType;
            }

            $resultingType = $this->getFunctionCallResult($methodDefinition, new AutoResolvingArgumentTypeBag($scope, $type->arguments), $calleeType);

            if ($calleeType instanceof SelfType) {
                return $resultingType;
            }

            // @todo resolve template type?
            $resultingType = $resultingType instanceof TemplateType
                ? ($resultingType->is ?: new UnknownType)
                : $resultingType;

            $res = $this->finalizeStatic($resultingType, $calleeType);

            return $res;
        }, $calleeAllTypes));
    }

    private function resolveStaticMethodCallReferenceType(Scope $scope, StaticMethodCallReferenceType $type): Type
    {
        if (! $contextualClassName = $this->resolveContextualClassName($scope, $type->callee)) {
            return new UnknownType;
        }

        $arguments = new AutoResolvingArgumentTypeBag($scope, $type->arguments);

        $isStaticCall = ! in_array($type->callee, StaticReference::KEYWORDS)
            || (in_array($type->callee, StaticReference::KEYWORDS) && $scope->context->functionDefinition?->isStatic);

        // Assuming callee here can be only string of known name. Reality is more complex than
        // that, but it is fine for now.

        // Attempting extensions broker before potentially giving up on type inference
        if ($isStaticCall && $returnType = Context::getInstance()->extensionsBroker->getStaticMethodReturnType(new StaticMethodCallEvent(
            callee: $contextualClassName,
            name: $type->methodName,
            scope: $scope,
            arguments: $arguments,
        ))) {
            return $returnType;
        }

        // Attempting extensions broker before potentially giving up on type inference
        if (! $isStaticCall && $scope->context->classDefinition) {
            $definingMethodName = ($definingClass = $scope->index->getClass($contextualClassName))
                ? $definingClass->getMethodDefiningClassName($type->methodName, $scope->index)
                : $contextualClassName;

            $returnType = Context::getInstance()->extensionsBroker->getMethodReturnType(new MethodCallEvent(
                instance: new SelfType($scope->context->classDefinition->name),
                name: $type->methodName,
                scope: $scope,
                arguments: $arguments,
                methodDefiningClassName: $definingMethodName,
            ));

            if ($returnType) {
                return $returnType;
            }
        }

        if (! $calleeDefinition = $this->index->getClass($contextualClassName)) {
            return new UnknownType;
        }

        $staticClassDefinition = in_array($type->callee, [StaticReference::PARENT, StaticReference::SELF], true)
            ? $scope->context->classDefinition
            : null;

        $methodDefinition = $staticClassDefinition && $staticClassDefinition->name !== $calleeDefinition->name
            ? $calleeDefinition->getMethodDefinitionForStaticClass($type->methodName, $staticClassDefinition, $scope)
            : $calleeDefinition->getMethodDefinition($type->methodName, $scope);

        if (! $methodDefinition) {
            return new NeverType;
        }

        $result = $this->getFunctionCallResult($methodDefinition, $arguments);

        if ($staticClassDefinition && $staticClassDefinition->name !== $calleeDefinition->name) {
            $selfClassName = $methodDefinition->definingClassName ?: $calleeDefinition->name;

            $result = (new TypeWalker)->map(
                $result,
                function (Type $t) use ($selfClassName) {
                    if ($t instanceof ObjectType && $t->name === StaticReference::SELF) {
                        return tap(clone $t, fn (ObjectType $cloned) => $cloned->name = $selfClassName);
                    }

                    return $t;
                },
            );
        }

        return $this->finalizeStatic(
            $result,
            new ObjectType($staticClassDefinition ? $staticClassDefinition->name : $contextualClassName), // @todo Generic can be here.
        );
    }

    private function resolveCallableCallReferenceType(Scope $scope, CallableCallReferenceType $type): Type
    {
        $callee = $this->resolveAndNormalizeCallee($scope, $type->callee);
        $arguments = new AutoResolvingArgumentTypeBag($scope, $type->arguments);

        $calleeAllTypes = $callee instanceof Union
            ? $callee->types
            : [$callee];

        return Union::wrap(array_map(function (Type $callee) use ($scope, $type, $arguments) {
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
                    scope: $scope,
                    arguments: $arguments,
                ));

                if ($returnType) {
                    return $returnType;
                }
            }

            if ($callee instanceof ObjectType) {
                return $this->resolve(
                    $scope,
                    new MethodCallReferenceType($callee, '__invoke', $type->arguments),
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

    private function resolveNewCallReferenceType(Scope $scope, NewCallReferenceType $type): Type
    {
        if (! $contextualClassName = $this->resolveContextualClassName($scope, $type->name)) {
            return new UnknownType;
        }

        $arguments = new AutoResolvingArgumentTypeBag($scope, $type->arguments);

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
            scope: $scope,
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

        $constructorDefinition = $classDefinition->getMethodDefinition('__construct', $scope);

        $templatesMap = (new TemplateTypesSolver)
            ->getClassConstructorContextTemplates(
                $classDefinition,
                $constructorDefinition,
                new AutoResolvingArgumentTypeBag($scope, $type->arguments),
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

    private function resolvePotentialMethodMutatingCallType(Scope $scope, PotentialMethodMutatingCallType $type): Type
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

        $resolvedSubject = $this->resolve($scope, $current);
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

                if ($this->isMutatingSelfMethod($scope, $callee, $call->methodName)) {
                    $mutatedSubject = $this->resolvePotentialMethodMutatingCall($scope, $call, $callee);

                    if ($mutatedSubject !== $resolvedSubject) {
                        $resolvedSubject = $mutatedSubject;
                        $pendingFinalization = $state;
                    }
                }

                // A different return object ends this expression's effects on the original variable.
                if ($index < count($state->calls) - 1 && ! $this->isSelfReturningMethodCall($scope, $callee, $call->methodName)) {
                    break;
                }
            }
        }

        return $resolvedSubject;
    }

    private function resolvePotentialMethodMutatingCall(
        Scope $scope,
        MethodCall $type,
        Type $callee,
    ): Type {
        $arguments = new AutoResolvingArgumentTypeBag($scope, $type->arguments);

        $calleeAllTypes = $callee instanceof Union
            ? $callee->types
            : [$callee];

        return Union::wrap(array_map(function (Type $callee) use ($scope, $type, $arguments) {
            $callee = $this->resolveStaticCalleeForMethodLookup($scope, $callee);

            if (! $callee instanceof ObjectType) {
                return $callee;
            }

            if (! $calleeDefinition = $this->index->getClass($callee->name)) {
                return $callee;
            }

            if (! $methodDefinition = $calleeDefinition->getMethodDefinition($type->methodName, $scope)) {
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

    private function isMutatingSelfMethod(Scope $scope, Type $type, string $methodName): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        if ($members === []) {
            return false;
        }

        foreach ($members as $member) {
            if (! $member instanceof ObjectType) {
                return false;
            }

            if (! $method = $member->getMethodDefinition($methodName, $scope)) {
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

    private function isSelfReturningMethodCall(Scope $scope, Type $type, string $methodName): bool
    {
        $members = $type instanceof Union ? $type->types : [$type];

        if ($members === []) {
            return false;
        }

        foreach ($members as $member) {
            if (! $member instanceof ObjectType) {
                return false;
            }

            if (! $method = $member->getMethodDefinition($methodName, $scope)) {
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

    private function resolvePropertyFetchReferenceType(Scope $scope, PropertyFetchReferenceType $type): Type
    {
        if ($type->resolveLate && $type->object instanceof TemplateType) {
            return new DeferredPropertyFetchType(
                $type->object,
                $type->propertyName,
                $scope,
                $type->isNullsafe,
                fallback: $type->object->is
                    ? $this->resolve($scope, new PropertyFetchReferenceType($type->object->is, $type->propertyName, $type->isNullsafe))
                    : null,
            );
        }

        $objectType = $this->resolveAndNormalizeCallee($scope, $type->object);
        $mayBeUndefinedInCoalesce = TypeHelper::mayBeUndefinedInCoalesce($objectType);
        $objectAllTypes = $objectType instanceof Union
            ? $objectType->types
            : [$objectType];

        $propertyType = Union::wrap(array_map(function (Type $objectType) use ($scope, $type, &$mayBeUndefinedInCoalesce) {
            $objectType = $this->resolveStaticCalleeForMethodLookup($scope, $objectType);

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

            $propertyType = $objectType->getPropertyType($type->propertyName, $scope);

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

    private function resolvePropertyAssignReferenceType(Scope $scope, PropertyAssignReferenceType $type): Type
    {
        $objectType = $this->resolve($scope, $type->object);

        if (! $objectType instanceof ObjectType) {
            return $objectType;
        }

        $assignedType = $this->resolve($scope, $type->value);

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
    private function resolveAndNormalizeCallee(Scope $scope, Type $callee): Type
    {
        if ($callee instanceof PropertyFetchReferenceType && $callee->resolveLate) {
            $callee = clone $callee;
            $callee->resolveLate = false;
        }

        return $this->normalizeResolvedCallee($this->resolve($scope, $callee));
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
    private function resolveContextualClassName(Scope $scope, Type|string $type): ?string
    {
        if ($type instanceof Type) {
            $resolvedNameType = $this->resolve($scope, $type);

            if ($resolvedNameType instanceof LiteralStringType) {
                return $resolvedNameType->value;
            }

            return null;
        }

        return $this->resolveClassName($scope, $type);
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
        if (! in_array($name, StaticReference::KEYWORDS)) {
            return $name;
        }

        return match ($name) {
            StaticReference::SELF => $scope->context->functionDefinition?->definingClassName,
            StaticReference::STATIC => $scope->context->classDefinition?->name,
            StaticReference::PARENT => ($definingClassName = $scope->context->functionDefinition?->definingClassName)
                ? $scope->index->getClass($definingClassName)?->parentFqn
                : null,
        };
    }
}
