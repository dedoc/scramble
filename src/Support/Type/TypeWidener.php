<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Support\Type\Literal\LiteralBooleanType;
use Dedoc\Scramble\Support\Type\Literal\LiteralFloatType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Illuminate\Http\Resources\MissingValue;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Enumerable;

class TypeWidener
{
    /**
     * @param  Type[]  $types
     */
    public function widen(array $types): Type
    {
        $items = $types;
        $changed = true;
        while ($changed) {
            $changed = false;

            for ($i = 0; $i < count($items); $i++) {
                for ($j = $i + 1; $j < count($items); $j++) {
                    $a = $items[$i];
                    $b = $items[$j];

                    $merged = $this->widenPair($a, $b) ?: $this->widenPair($b, $a);

                    if ($merged !== null) {
                        unset($items[$i], $items[$j]);
                        $items[] = $merged;
                        $items = array_values($items);
                        $changed = true;

                        continue 3;
                    }
                }
            }
        }

        return Union::wrap($items);
    }

    private function widenPair(Type $a, Type $b): ?Type
    {
        // MissingValue carries property-presence information and must survive widening.
        // mixed|MissingValue -> mixed|MissingValue
        if ($a instanceof MixedType && $b->isInstanceOf(MissingValue::class)) {
            return null;
        }

        // mixed|* -> mixed
        if ($a instanceof MixedType) {
            return new MixedType;
        }

        // true|false -> bool
        if (
            ($a instanceof LiteralBooleanType && $a->value === true)
            && ($b instanceof LiteralBooleanType && $b->value === false)
        ) {
            return new BooleanType;
        }

        // bool|false or bool|true -> bool
        if (
            ($a instanceof BooleanType && ! $a instanceof LiteralBooleanType)
            && $b instanceof LiteralBooleanType
        ) {
            return new BooleanType;
        }

        // int|42 -> int
        if (
            ($a instanceof IntegerType && ! $a instanceof LiteralIntegerType)
            && $b instanceof LiteralIntegerType
        ) {
            return new IntegerType;
        }

        // float|42 -> float (?)
        if (
            ($a instanceof FloatType && ! $a instanceof LiteralFloatType)
            && ($b instanceof LiteralFloatType || $b instanceof LiteralIntegerType)
        ) {
            return new FloatType;
        }

        // string|'wow' -> string, string|non-empty-string -> string
        if (
            $a::class === StringType::class
            && ($b instanceof LiteralStringType || $b instanceof NonEmptyStringType)
        ) {
            return $a;
        }

        // non-empty-string|'' -> string, non-empty-string|'wow' -> non-empty-string
        if (
            $a instanceof NonEmptyStringType
            && $b instanceof LiteralStringType
        ) {
            return $b->value === ''
                ? (new StringType)->mergeAttributes($a->attributes())
                : $a;
        }

        // array<T>|non-empty-array<T> -> array<T>
        if (
            $a::class === ArrayType::class
            && $b instanceof NonEmptyArrayType
            && $a->accepts($b)
        ) {
            return $a;
        }

        // list{}|array<T> -> array<T>
        if ($a instanceof KeyedArrayType && count($a->items) === 0 && $b instanceof ArrayType) {
            return $b instanceof NonEmptyArrayType
                ? (new ArrayType($b->value, $b->key))->mergeAttributes($b->attributes())
                : $b;
        }

        if (
            $a instanceof Generic
            && $b instanceof Generic
            && $a->name === $b->name
            && ($a->isInstanceOf(Enumerable::class)
                || $a->isInstanceOf(AbstractPaginator::class)
                || $a->isInstanceOf(AbstractCursorPaginator::class))
        ) {
            return new Generic($a->name, [
                (new Union([$a->templateTypes[0] ?? new UnknownType, $b->templateTypes[0] ?? new UnknownType]))->widen(),
                (new Union([$a->templateTypes[1] ?? new UnknownType, $b->templateTypes[1] ?? new UnknownType]))->widen(),
            ]);
        }

        return null;
    }
}
