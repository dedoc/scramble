<?php

namespace Dedoc\Scramble\Infer\Extensions\Event;

use Dedoc\Scramble\Infer\Contracts\ArgumentTypeBag;
use Dedoc\Scramble\Infer\Extensions\Event\Concerns\ArgumentTypesAware;
use Dedoc\Scramble\Infer\Extensions\Event\Concerns\DeprecatedScope;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\CallContext;

class StaticMethodCallEvent
{
    use ArgumentTypesAware;
    use DeprecatedScope;

    public function __construct(
        public readonly string $callee,
        public readonly string $name,
        public readonly ArgumentTypeBag $arguments,
        public readonly Index $index,
        private readonly CallContext $context,
    ) {}

    public function getDefinition()
    {
        return $this->index->getClass($this->getCallee());
    }

    public function getCallee()
    {
        return $this->callee;
    }

    public function getName()
    {
        return $this->name;
    }
}
