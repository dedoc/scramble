<?php

namespace Dedoc\Scramble\Support\Type;

class NonEmptyArrayType extends ArrayType
{
    protected function acceptsAtomic(Type $otherType): bool
    {
        if ($otherType instanceof KeyedArrayType) {
            $hasRequiredItem = collect($otherType->items)->contains(
                fn (ArrayItemType_ $item) => (! $item->isOptional && ! $item->shouldUnpack)
                    || ($item->shouldUnpack && (new self)->accepts($item->value))
            );

            if (! $hasRequiredItem) {
                return false;
            }
        }

        return parent::acceptsAtomic($otherType);
    }

    public function toString(): string
    {
        return 'non-empty-'.parent::toString();
    }
}
