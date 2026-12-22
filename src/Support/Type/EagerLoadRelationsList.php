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

        return self::fromPaths($this->flattenRelations($relationsType));
    }

    /**
     * Like Eloquent's with(), register each parent as a separate eager load.
     *
     * @param  list<string>  $paths
     */
    public static function fromPaths(array $paths): KeyedArrayType
    {
        $items = [];

        foreach ($paths as $path) {
            $prefix = '';
            foreach (explode('.', $path) as $segment) {
                $relation = $prefix.$segment;
                $items[$relation] ??= new ArrayItemType_(null, new LiteralStringType($relation));
                $prefix = $relation.'.';
            }
        }

        return new KeyedArrayType(array_values($items), isList: true);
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

                $paths[] = $path;

                if ($item->value instanceof KeyedArrayType) {
                    array_push($paths, ...$this->flattenRelations($item->value, $path.'.'));
                }

                continue;
            }

            if ($item->value instanceof LiteralStringType) {
                $paths[] = $prefix.$item->value->value;
            }
        }

        return $paths;
    }
}
