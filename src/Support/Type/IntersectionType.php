<?php

namespace Dedoc\Scramble\Support\Type;

class IntersectionType extends AbstractType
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

    public function isSame(Type $type)
    {
        if (! $type instanceof static) {
            return false;
        }

        if (count($this->types) !== count($type->types)) {
            return false;
        }

        $otherTypes = array_values($type->types);

        return collect(array_values($this->types))
            ->every(fn (Type $t, int $i) => $t->isSame($otherTypes[$i]));
    }

    public function toString(): string
    {
        return implode('&', array_map(fn ($t) => $t->toString(), $this->types));
    }
}
