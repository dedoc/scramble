<?php

namespace Dedoc\Scramble\Infer\Definition;

use Dedoc\Scramble\Infer\Flow\Nodes;
use Dedoc\Scramble\Infer\FlowBuilder;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Reference\StaticReference;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\UnknownType;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeTraverser;

class FunctionLikeAstDefinition extends FunctionLikeDefinition
{
    private ?FunctionLikeDefinition $declarationDefinition = null;

    private ?FunctionLike $astNode = null;

    private ?Nodes $flowContainer = null;

    public function setDeclarationDefinition(?FunctionLikeDefinition $declarationDefinition): self
    {
        $this->declarationDefinition = $declarationDefinition;

        return $this;
    }

    public function getDeclarationDefinition(): ?FunctionLikeDefinition
    {
        return $this->declarationDefinition;
    }

    public function setAstNode(FunctionLike $astNode): self
    {
        $this->astNode = $astNode;

        return $this;
    }

    public function getAstNode(): FunctionLike
    {
        if (! $this->astNode) {
            /**
             * @see \Dedoc\Scramble\Infer\DefinitionBuilders\FunctionLikeAstDefinitionBuilder
             */
            throw new \LogicException('AST node must be set before accessing it on FunctionLikeAstDefinition');
        }

        return $this->astNode;
    }

    public function copyFromParent(): self
    {
        // Inherited AST methods are analyzed again in the child class.
        return $this;
    }

    public function getScope(): Scope
    {
        return parent::getScope() ?? throw new \LogicException('Scope must be set before accessing it on FunctionLikeAstDefinition');
    }

    public function getFlowContainer(): Nodes
    {
        if ($this->flowContainer) {
            return $this->flowContainer;
        }

        $traverser = new NodeTraverser;

        $traverser->addVisitor($flowBuilder = new FlowBuilder(
            $this->type->arguments, // parameters
            $this->getScope(),
        ));

        $traverser->traverse([$this->getAstNode()]);

        return $this->flowContainer = $flowBuilder->flowNodes;
    }

    public function getInferredReturnType(): Type
    {
        return parent::getReturnType();
    }

    public function getReturnType(): Type
    {
        $inferredReturnType = $this->getInferredReturnType();

        if ($inferredReturnType->getAttribute('fromScrambleReturn') === true) {
            return $inferredReturnType;
        }

        if (! $returnDeclarationType = $this->getDeclarationDefinition()?->getReturnType()) {
            return $inferredReturnType;
        }

        if ($returnDeclarationType instanceof ObjectType
            && $returnDeclarationType->name === StaticReference::STATIC
            && $inferredReturnType instanceof Generic
            && $inferredReturnType->name === $this->getScope()->context->classDefinition?->name) {
            return tap($inferredReturnType->clone(), fn (Generic $type) => $type->name = StaticReference::STATIC);
        }

        if ($returnDeclarationType instanceof ObjectType
            && $returnDeclarationType->name === StaticReference::SELF
            && $this->definingClassName) {
            $returnDeclarationType = new ObjectType($this->definingClassName);
        }

        return $this->prefersInferredReturnType($returnDeclarationType, $inferredReturnType)
            ? $inferredReturnType
            : $returnDeclarationType;
    }

    private function prefersInferredReturnType(?Type $declarationType, Type $inferredType): bool
    {
        if (! $declarationType || $declarationType instanceof UnknownType) {
            return true;
        }

        if ($inferredType instanceof TemplateType) {
            return true;
        }

        if ($declarationType->accepts($inferredType)) {
            return true;
        }

        if ($inferredType->acceptedBy($declarationType)) {
            return true;
        }

        return false;
    }
}
