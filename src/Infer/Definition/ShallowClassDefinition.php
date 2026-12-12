<?php

namespace Dedoc\Scramble\Infer\Definition;

use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Support\InferExtensions\ShallowFunctionDefinition;

class ShallowClassDefinition extends ClassDefinition
{
    protected function lazilyLoadMethodDefinition(string $name): ?FunctionLikeDefinition
    {
        return $this->methods[$name] ?? null;
    }

    public function getMethodDefinition(string $name, Scope $scope = new GlobalScope, array $indexBuilders = [], bool $withSideEffects = false): ?FunctionLikeDefinition
    {
        $methodDefinition = $this->getUnresolvedShallowMethodDefinition($name);

        if ($methodDefinition instanceof ShallowFunctionDefinition) {
            return $this->resolveMethodDefinitionReferences($methodDefinition, $this, $scope);
        }

        return $methodDefinition;
    }

    public function getMethodDefinitionForStaticClass(
        string $name,
        ClassDefinition $staticClassDefinition,
        Scope $scope = new GlobalScope,
        array $indexBuilders = [],
        bool $withSideEffects = false,
    ): ?FunctionLikeDefinition {
        if ($staticClassDefinition->name === $this->name) {
            return $this->getMethodDefinition($name, $scope, $indexBuilders, $withSideEffects);
        }

        $methodDefinition = $this->getUnresolvedShallowMethodDefinition($name);

        if (! $methodDefinition instanceof ShallowFunctionDefinition) {
            return $methodDefinition;
        }

        $resolvedMethodDefinition = $this->resolvedMethodsForStaticClass[$staticClassDefinition->name][$name]
            ??= $methodDefinition->cloneUnresolved();

        return $this->resolveMethodDefinitionReferences($resolvedMethodDefinition, $staticClassDefinition, $scope);
    }

    private function getUnresolvedShallowMethodDefinition(string $name): ?FunctionLikeDefinition
    {
        if ($this->isMethodDefinedInNonAstAnalyzableTrait($name)) {
            return $this->getFunctionLikeDefinitionBuiltFromReflection($name);
        }

        return $this->getMethodDefinitionWithoutAnalysis($name) ?: $this->getFunctionLikeDefinitionBuiltFromReflection($name);
    }
}
