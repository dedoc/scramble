<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;

class ArrayType extends AbstractType
{
    public function __construct(
        public Type $value = new MixedType,
        public Type $key = new IntegerType,
    ) {}

    public function nodes(): array
    {
        return ['value', 'key'];
    }

    public function getOffsetValueType(Type $offset): Type
    {
        return TypeHelper::markMayBeUndefinedInCoalesce($this->value);
    }

    protected function acceptsAtomic(Type $otherType): bool
    {
        $isBareArray = $this->key::class === IntegerType::class && $this->value instanceof MixedType;

        if ($otherType instanceof self) {
            if (! parent::acceptsAtomic($otherType)) {
                return false;
            }

            if (! $this->value->accepts($otherType->value)) {
                return false;
            }

            if (! $isBareArray && ! $this->key->accepts($otherType->key)) {
                return false;
            }

            return true;
        }

        if ($otherType instanceof KeyedArrayType) {
            if ($isBareArray) {
                return true;
            }

            $baseArray = new self($this->value, $this->key);

            foreach ($otherType->items as $item) {
                if ($item->shouldUnpack) {
                    if (! $baseArray->accepts($item->value)) {
                        return false;
                    }

                    continue;
                }

                if (! $this->value->accepts($item->value)) {
                    return false;
                }

                $itemKeyType = $item->keyType ?? match (true) {
                    is_string($item->key) => new LiteralStringType($item->key),
                    is_int($item->key) => new LiteralIntegerType($item->key),
                    default => new IntegerType,
                };

                if (! $this->key->accepts($itemKeyType)) {
                    return false;
                }
            }

            if ($otherType->unsealed instanceof self && ! $baseArray->accepts($otherType->unsealed)) {
                return false;
            }

            return true;
        }

        return false;
    }

    public function isSame(Type $type)
    {
        return false;
    }

    public function toString(): string
    {
        if ($this->key instanceof IntegerType) {
            return sprintf('array<%s>', $this->value->toString());
        }

        return sprintf('array<%s, %s>', $this->key->toString(), $this->value->toString());
    }
}
