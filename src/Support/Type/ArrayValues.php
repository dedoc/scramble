<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Infer\Extensions\Event\ReferenceResolutionEvent;
use Dedoc\Scramble\Infer\Extensions\ResolvingType;

class ArrayValues implements ResolvingType
{
    public function resolve(ReferenceResolutionEvent $event): ?Type
    {
        $type = $event->type;

        if (! $type instanceof Generic || $type->name !== self::class || count($type->templateTypes) !== 1) {
            return null;
        }

        $array = $type->templateTypes[0];

        if (! $array instanceof KeyedArrayType) {
            return null;
        }

        return new KeyedArrayType(array_map(
            fn (ArrayItemType_ $item) => new ArrayItemType_(null, $item->value),
            array_values($array->items),
        ), isList: true);
    }
}
