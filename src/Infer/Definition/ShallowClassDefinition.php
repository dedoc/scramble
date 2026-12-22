<?php

namespace Dedoc\Scramble\Infer\Definition;

class ShallowClassDefinition extends ClassDefinition
{
    protected function lazilyLoadMethodDefinition(string $name): ?FunctionLikeDefinition
    {
        $method = $this->methods[$name] ?? null;

        return $method?->isFullyAnalyzed() ? $method : null;
    }
}
