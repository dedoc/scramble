<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Support\Type\Contracts\LateResolvingType;

class IntersectionType extends AbstractType implements LateResolvingType
{
    /** @var Type[] */
    public array $types;

    public function __construct(array $types)
    {
        $this->types = $types;
    }

    public function nodes(): array
    {
        return ['types'];
    }

    public function resolve(): Type
    {
        if (! $this->isResolvable()) {
            return $this;
        }

        return array_reduce(
            $this->types,
            fn (Type $result, Type $type) => $result->intersect($type),
            new MixedType,
        );
    }

    public function isResolvable(): bool
    {
        return collect($this->types)->every(fn (Type $type) => TypeHelper::isResolvable($type));
    }

    public function isSame(Type $type)
    {
        return $type instanceof static
            && collect($this->types)->every(fn (Type $t, $i) => $t->isSame($type->types[$i]));
    }

    public function toString(): string
    {
        return implode('&', array_map(fn ($t) => $t->toString(), $this->types));
    }
}
