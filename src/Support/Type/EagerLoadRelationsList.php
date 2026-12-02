<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Infer\Extensions\Event\ReferenceResolutionEvent;
use Dedoc\Scramble\Infer\Extensions\ResolvingType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;

class EagerLoadRelationsList implements ResolvingType
{
    public function resolve(ReferenceResolutionEvent $event): ?Type
    {
        $type = $event->type;

        if (! $type instanceof Generic || $type->name !== self::class) {
            return null;
        }

        if (count($type->templateTypes) !== 1) {
            return null;
        }

        $relationsType = $type->templateTypes[0];

        if (! $relationsType instanceof KeyedArrayType) {
            return new KeyedArrayType([], isList: true);
        }

        return new KeyedArrayType(
            array_map(
                fn (string $path) => new ArrayItemType_(null, new LiteralStringType($path)),
                $this->flattenRelations($relationsType),
            ),
            isList: true,
        );
    }

    /**
     * @return list<string>
     */
    private function flattenRelations(KeyedArrayType $relationsType, string $prefix = ''): array
    {
        $paths = [];

        foreach ($relationsType->items as $item) {
            if (is_string($item->key)) {
                $path = $prefix.$item->key;

                $nestedPaths = $item->value instanceof KeyedArrayType
                    ? $this->flattenRelations($item->value, $path.'.')
                    : [];

                array_push($paths, ...($nestedPaths ?: [$path]));

                continue;
            }

            if ($item->value instanceof LiteralStringType) {
                $paths[] = $prefix.$item->value->value;
            }
        }

        return $paths;
    }
}
