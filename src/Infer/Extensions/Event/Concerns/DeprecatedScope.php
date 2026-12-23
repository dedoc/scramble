<?php

namespace Dedoc\Scramble\Infer\Extensions\Event\Concerns;

use Dedoc\Scramble\Infer\Scope\Scope;

/**
 * @property-read Scope $scope Deprecated. Use $index for definition lookups.
 */
trait DeprecatedScope
{
    private ?Scope $scope = null;

    /** @deprecated Use $index for definition lookups. */
    public function __get(string $name): ?Scope
    {
        if ($name === 'scope') {
            return $this->scope ??= $this->context->toScope($this->index);
        }

        trigger_error('Undefined property: '.self::class.'::$'.$name, E_USER_WARNING);

        return null;
    }

    public function __isset(string $name): bool
    {
        return $name === 'scope';
    }
}
