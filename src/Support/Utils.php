<?php

namespace Dedoc\Scramble\Support;

use Dedoc\Scramble\Support\Generator\Components;
use DeepCopy\DeepCopy;
use DeepCopy\Filter\KeepFilter;
use DeepCopy\Matcher\PropertyTypeMatcher;

class Utils
{
    /**
     * @template T
     *
     * @param  T  $value
     * @return T
     */
    public static function deepCopy(mixed $value): mixed
    {
        $copier = new DeepCopy;

        $copier->addFilter(
            new KeepFilter,
            new PropertyTypeMatcher(Components::class)
        );

        return $copier->copy($value);
    }
}
