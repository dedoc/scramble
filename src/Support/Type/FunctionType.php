<?php

namespace Dedoc\Scramble\Support\Type;

use Closure;

class FunctionType extends AbstractType implements FunctionLikeType
{
    public string $name;

    public array $arguments;

    public Type $returnType;

    /**
     * Native or phpdoc return from the AST pass. Not a type-graph node, so
     * resolution still walks `$returnType` (the inferred body, including references).
     */
    public ?Type $declaredReturnType = null;

    public array $templates = [];

    /**
     * @var array<Type>
     */
    public array $exceptions;

    public function __construct(
        string $name,
        $arguments = [],
        $returnType = null,
        $exceptions = []
    ) {
        $this->name = $name;
        $this->arguments = $arguments;
        $this->returnType = $returnType ?: new VoidType;
        $this->exceptions = $exceptions;
    }

    public function nodes(): array
    {
        return ['returnType', 'arguments'];
    }

    public function setReturnType(Type $type): self
    {
        $this->returnType = $type;

        return $this;
    }

    public function getReturnType(): Type
    {
        return $this->returnType;
    }

    public function acceptedBy(Type $otherType): bool
    {
        return parent::acceptedBy($otherType)
            || ($otherType instanceof ObjectType && $otherType->name === 'callable')
            || $otherType->isInstanceOf(Closure::class);
    }

    public function isSame(Type $type)
    {
        return $type instanceof static
            && $this->returnType->isSame($type->returnType)
            && count($this->arguments) === count($type->arguments)
            && collect(array_values($this->arguments))->every(fn (Type $t, $i) => $t->isSame(array_values($type->arguments)[$i]));
    }

    public function toString(): string
    {
        return sprintf(
            '%s(%s): %s',
            $this->templates ? sprintf('<%s>', implode(', ', array_map(fn ($t) => $t->toDefinitionString(), $this->templates))) : '',
            implode(', ', array_map(fn ($t) => $t->toString(), $this->arguments)),
            $this->returnType->toString(),
        );
    }
}
