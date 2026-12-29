<?php

namespace Dedoc\Scramble\RuleTransformers;

use BackedEnum;
use Dedoc\Scramble\Contracts\RuleTransformer;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\RuleTransforming\NormalizedRule;
use Dedoc\Scramble\Support\RuleTransforming\RuleTransformerContext;
use Illuminate\Support\Stringable;
use Illuminate\Validation\Rules\In;
use UnitEnum;

class InRule implements RuleTransformer
{
    public function shouldHandle(NormalizedRule $rule): bool
    {
        return $rule->is('in') || $rule->instanceOf(In::class);
    }

    public function toSchema(Type $previous, NormalizedRule $rule, RuleTransformerContext $context): Type
    {
        if ($rule->instanceOf(In::class)) {
            $values = $rule->properties()->array('values');

            if ($values === null) {
                return $previous;
            }

            $enum = [];
            foreach ($values as $value) {
                $value = $value instanceof BackedEnum ? $value->value : ($value instanceof UnitEnum ? $value->name : $value);
                if (! is_scalar($value) && $value !== null) {
                    return $previous;
                }

                $enum[] = (string) $value;
            }
        } else {
            $enum = collect($rule->getParameters())
                ->mapInto(Stringable::class)
                ->map(fn (Stringable $v) => (string) $v->trim('"')->replace('""', '"'))
                ->values()
                ->all();
        }

        $target = $previous instanceof ArrayType ? $previous->items : $previous;

        if ($target instanceof NumberType) {
            $enum = array_map(function (string $value) use ($target) {
                if (! is_numeric($value)) {
                    return $value;
                }

                $number = $value + 0;
                if ($target instanceof IntegerType && ! is_int($number)) {
                    return $value;
                }

                // Laravel compares the string representation of the input strictly.
                return (string) $number === $value ? $number : $value;
            }, $enum);
        }

        $target->enum($enum);

        return $previous;
    }
}
