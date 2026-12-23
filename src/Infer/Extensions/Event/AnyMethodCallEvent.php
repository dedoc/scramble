<?php

namespace Dedoc\Scramble\Infer\Extensions\Event;

use Dedoc\Scramble\Infer\Contracts\ArgumentTypeBag;
use Dedoc\Scramble\Infer\Definition\ClassDefinition;
use Dedoc\Scramble\Infer\Extensions\Event\Concerns\ArgumentTypesAware;
use Dedoc\Scramble\Infer\Extensions\Event\Concerns\DeprecatedScope;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\CallContext;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

class AnyMethodCallEvent
{
    use ArgumentTypesAware;
    use DeprecatedScope;

    public function __construct(
        public readonly Type $instance,
        public readonly string $name,
        public readonly ArgumentTypeBag $arguments,
        public readonly ?string $methodDefiningClassName,
        public readonly Index $index,
        private readonly CallContext $context,
    ) {}

    public function getDefinition(): ?ClassDefinition
    {
        return $this->instance instanceof ObjectType
            ? $this->index->getClass($this->instance->name)
            : null;
    }

    public function getInstance(): Type
    {
        return $this->instance;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
