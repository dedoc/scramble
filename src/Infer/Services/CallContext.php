<?php

namespace Dedoc\Scramble\Infer\Services;

use Dedoc\Scramble\Infer\Definition\ClassDefinition;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Support\Type\FunctionType;

/**
 * @internal
 */
class CallContext
{
    public function __construct(
        public ?ClassDefinition $calledClass = null,
        public ?string $definingClassName = null,
        // TODO: Static call dispatch should check the target method's isStatic; this flag describes the enclosing method.
        public bool $isStatic = false,
    ) {}

    public static function global(): self
    {
        return new self;
    }

    public static function forMethod(ClassDefinition $calledClass, FunctionLikeDefinition $method): self
    {
        return new self(
            calledClass: $calledClass,
            definingClassName: $method->definingClassName,
            isStatic: $method->isStatic,
        );
    }

    /**
     * @deprecated
     *
     * @internal
     */
    public static function fromScope(Scope $scope): self
    {
        $function = $scope->functionDefinition();

        return new self(
            calledClass: $scope->classDefinition(),
            definingClassName: $function?->definingClassName,
            isStatic: $function->isStatic ?? false,
        );
    }

    /**
     * @deprecated
     *
     * @internal
     */
    public function toScope(Index $index): Scope
    {
        $scope = new GlobalScope($index);
        $scope->context->classDefinition = $this->calledClass;

        if ($this->definingClassName !== null || $this->isStatic) {
            $scope->context->functionDefinition = new FunctionLikeDefinition(
                new FunctionType('anonymous'),
                definingClassName: $this->definingClassName,
                isStatic: $this->isStatic,
            );
        }

        return $scope;
    }
}
