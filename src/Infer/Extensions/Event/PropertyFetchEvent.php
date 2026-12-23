<?php

namespace Dedoc\Scramble\Infer\Extensions\Event;

use Dedoc\Scramble\Infer\Extensions\Event\Concerns\DeprecatedScope;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\CallContext;
use Dedoc\Scramble\Support\Type\ObjectType;

class PropertyFetchEvent
{
    use DeprecatedScope;

    public function __construct(
        public readonly ObjectType $instance,
        public readonly string $name,
        public readonly Index $index,
        private readonly CallContext $context,
    ) {}

    public function getDefinition()
    {
        return $this->index->getClass($this->getInstance()->name);
    }

    public function getInstance()
    {
        return $this->instance;
    }

    public function getName()
    {
        return $this->name;
    }
}
