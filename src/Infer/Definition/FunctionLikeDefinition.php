<?php

namespace Dedoc\Scramble\Infer\Definition;

use Dedoc\Scramble\Infer\DefinitionBuilders\SelfOutTypeBuilder;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;

class FunctionLikeDefinition
{
    public bool $isFullyAnalyzed = false;

    public bool $referencesResolved = false;

    public ?Generic $selfOutType;

    private ?FunctionType $unresolvedType = null;

    /**
     * @var array<string, Type>|null
     */
    private ?array $unresolvedArgumentsDefaults = null;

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

    public function getReturnType(): Type
    {
        return $this->type->getReturnType();
    }

    /**
     * When analyzing parent classes, function like definitions are "copied" from parent class. When function
     * like is sourced from AST, we don't want to make a deep clone to save some memory (is the difference really makes sense?)
     * as the definition will be re-build to the specifics of a given class. However, other types of fn definitions
     * may override this method and do a deeper cloning (or cloning at all!).
     */
    public function copyFromParent(): self
    {
        return $this;
    }

    public function snapshotUnresolved(): void
    {
        if ($this->unresolvedType !== null) {
            return;
        }

        $this->unresolvedType = $this->cloneFunctionType($this->type);
        $this->unresolvedArgumentsDefaults = $this->cloneArgumentsDefaults($this->argumentsDefaults);
    }

    public function cloneUnresolved(): static
    {
        $copy = clone $this;
        $copy->type = $this->cloneFunctionType($this->unresolvedType ?? $this->type);
        $copy->argumentsDefaults = $this->cloneArgumentsDefaults($this->unresolvedArgumentsDefaults ?? $this->argumentsDefaults);
        $copy->unresolvedType = null;
        $copy->unresolvedArgumentsDefaults = null;
        $copy->referencesResolved = false;

        return $copy;
    }

    private function cloneFunctionType(FunctionType $type): FunctionType
    {
        $cloned = $type->clone();
        $cloned->exceptions = array_map(
            fn (Type $exception) => $exception instanceof TemplateType ? $exception : $exception->clone(),
            $type->exceptions,
        );

        return $cloned;
    }

    /**
     * @param  array<string, Type>  $argumentsDefaults
     * @return array<string, Type>
     */
    private function cloneArgumentsDefaults(array $argumentsDefaults): array
    {
        return array_map(
            fn (Type $default) => $default instanceof TemplateType ? $default : $default->clone(),
            $argumentsDefaults,
        );
    }
}
