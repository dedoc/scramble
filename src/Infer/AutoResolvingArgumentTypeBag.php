<?php

namespace Dedoc\Scramble\Infer;

use Dedoc\Scramble\Infer\Contracts\ArgumentTypeBag;
use Dedoc\Scramble\Infer\Services\CallContext;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\UnknownType;

class AutoResolvingArgumentTypeBag implements ArgumentTypeBag
{
    /**
     * @param  array<array-key, Type>  $arguments
     */
    public function __construct(
        private array $arguments,
        private ReferenceTypeResolver $resolver,
        private CallContext $callContext,
    ) {}

    public function get(string $name, int $position, ?Type $default = new UnknownType): ?Type
    {
        if ($argumentType = $this->arguments[$name] ?? $this->arguments[$position] ?? null) {
            return $this->resolver->resolveInContext($argumentType, $this->callContext);
        }

        return $default;
    }

    public function map(callable $cb): ArgumentTypeBag
    {
        return new self(
            collect($this->arguments)->map(fn ($t, $key) => $cb($t, $key))->all(),
            $this->resolver,
            $this->callContext,
        );
    }

    public function all(): array
    {
        return array_map(
            fn (Type $type) => $this->resolver->resolveInContext($type, $this->callContext),
            $this->arguments,
        );
    }

    public function count(): int
    {
        return count($this->arguments);
    }

    /** @return array<array-key, Type> */
    public function allUnresolved(): array
    {
        return $this->arguments;
    }
}
