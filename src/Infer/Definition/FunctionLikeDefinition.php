<?php

namespace Dedoc\Scramble\Infer\Definition;

use Dedoc\Scramble\Infer\DefinitionBuilders\SelfOutTypeBuilder;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Infer\Scope\ScopeContext;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\Type;

class FunctionLikeDefinition
{
    private ?Scope $scope = null;

    private ?Type $resolvedReturnType = null;

    public bool $isFullyAnalyzed = false;

    /** Whether parameter defaults and exceptions have been resolved. */
    public bool $referencesResolved = false;

    public ?Generic $selfOutType;

    /**
     * @param  array<string, Type>  $argumentsDefaults  A map where the key is arg name and value is a default type.
     */
    public function __construct(
        public FunctionType $type,
        public array $argumentsDefaults = [],
        public ?string $definingClassName = null,
        public bool $isStatic = false,
        public ?SelfOutTypeBuilder $selfOutTypeBuilder = null,
    ) {}

    public function isFullyAnalyzed(): bool
    {
        return $this->isFullyAnalyzed;
    }

    public function addArgumentDefault(string $paramName, Type $type): self
    {
        $this->argumentsDefaults[$paramName] = $type;

        return $this;
    }

    public function getSelfOutType(): ?Generic
    {
        return $this->selfOutType ??= $this->selfOutTypeBuilder?->build();
    }

    public function setScope(Scope $scope): static
    {
        $this->scope = $scope;
        $this->resolvedReturnType = null;

        return $this;
    }

    public function getScope(): ?Scope
    {
        return $this->scope;
    }

    public function withCalledClass(ClassDefinition $class): static
    {
        if (! $this->scope || $this->scope->classDefinition() === $class) {
            return $this;
        }

        $method = clone $this;
        $scope = clone $this->scope;
        $scope->context = new ScopeContext($class, $method);

        return $method->setScope($scope);
    }

    public function getReturnType(): Type
    {
        if (! $this->scope) {
            return $this->type->getReturnType();
        }

        return $this->resolvedReturnType ??= ReferenceTypeResolver::getInstance()
            ->resolve($this->scope, $this->type->getReturnType());
    }

    /** @return Type[] */
    public function getExceptionTypes(): array
    {
        return $this->type->exceptions;
    }

    public function copyFromParent(): self
    {
        $copy = clone $this;
        $copy->type = $this->type->clone();
        $copy->scope = null;
        $copy->resolvedReturnType = null;
        $copy->referencesResolved = false;

        return $copy;
    }
}
