<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;

class NonEmptyStringType extends StringType
{
    public function toString(): string
    {
        return 'non-empty-string';
    }

    protected function acceptsAtomic(Type $otherType): bool
    {
        if ($otherType instanceof LiteralStringType) {
            return $otherType->value !== '';
        }

        return parent::acceptsAtomic($otherType);
    }
}
