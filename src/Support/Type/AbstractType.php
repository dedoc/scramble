<?php

namespace Dedoc\Scramble\Support\Type;

use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Scope\Scope;

abstract class AbstractType implements Type
{
    use TypeAttributes;

    /**
     * @deprecated Will be removed in the next BC-containing release.
     */
    public ?Type $original = null;

    /**
     * @deprecated Will be removed in the next BC-containing release.
     *
     * @return $this
     */
    public function setOriginal(?Type $original): self
    {
        $this->original = $original; // @phpstan-ignore property.deprecated

        return $this;
    }

    /**
     * @deprecated Will be removed in the next BC-containing release.
     */
    public function getOriginal(): ?Type
    {
        return $this->original; // @phpstan-ignore property.deprecated
    }

    public function nodes(): array
    {
        return [];
    }

    public function isInstanceOf(string $className): bool
    {
        return false;
    }

    public function accepts(Type $otherType): bool
    {
        if ($otherType instanceof Union || $otherType instanceof ConditionalType) {
            $types = $otherType instanceof Union ? $otherType->types : [$otherType->ifTrue, $otherType->ifFalse];

            foreach ($types as $type) {
                if ($type instanceof NeverType) {
                    continue;
                }

                if (! $this->accepts($type)) {
                    return false;
                }
            }

            return true;
        }

        return $this->acceptsAtomic($otherType);
    }

    protected function acceptsAtomic(Type $otherType): bool
    {
        return is_a($otherType::class, $this::class, true);
    }

    public function acceptedBy(Type $otherType): bool
    {
        return is_a($this::class, $otherType::class, true);
    }

    public function intersect(Type $otherType): Type
    {
        if ($this instanceof NeverType) {
            return $this;
        }

        if ($otherType instanceof NeverType || $this instanceof MixedType) {
            return $otherType;
        }

        if ($otherType instanceof UnknownType || $otherType instanceof MixedType || $this === $otherType) {
            return $this;
        }

        if ($this instanceof TemplateType && $this->is && $otherType->accepts($this->is)) {
            return $this;
        }

        if ($otherType instanceof TemplateType && $otherType->is && $this->accepts($otherType->is)) {
            return $otherType;
        }

        if (! TypeHelper::isResolvable($this) || ! TypeHelper::isResolvable($otherType)) {
            return new IntersectionType([$this, $otherType]);
        }

        if ($this instanceof Union) {
            $types = array_filter(
                array_map(fn (Type $type) => $type->intersect($otherType), $this->types),
                fn (Type $type) => ! $type instanceof NeverType,
            );

            return count($types) ? TypeHelper::mergeTypes(...$types) : new NeverType;
        }

        if ($otherType instanceof Union) {
            return $otherType->intersect($this);
        }

        if ($this->accepts($otherType) || $otherType->acceptedBy($this)) {
            return $otherType;
        }

        if ($otherType->accepts($this) || $this->acceptedBy($otherType)) {
            return $this;
        }

        return new NeverType;
    }

    public function getPropertyType(string $propertyName, Scope $scope): Type
    {
        $className = $this::class;

        return new UnknownType("Cannot get a property type [$propertyName] on type [{$className}]");
    }

    public function getOffsetValueType(Type $offset): Type
    {
        return new UnknownType('Cannot get an offset value type '.$this::class);
    }

    public function widen(): Type
    {
        return $this;
    }

    public function getMethodDefinition(string $methodName, Scope $scope = new GlobalScope): ?FunctionLikeDefinition
    {
        return null;
    }

    /**
     * Creates a deep clone of the type.
     *
     * Note that template types are not cloned but rather kept as is due to templates replacement in the generics
     * is made via reference comparison, not just via names. For now.
     */
    public function clone(): static
    {
        $cloned = clone $this;

        foreach ($cloned->nodes() as $nodeName) {
            /** @var Type|Type[] $nodeValue */
            $nodeValue = $cloned->$nodeName;

            if ($nodeValue instanceof TemplateType) {
                continue;
            }

            if (! $nodeValue) {
                continue;
            }

            if (! is_array($nodeValue)) {
                $cloned->$nodeName = $nodeValue->clone();

                continue;
            }

            /** @var Type $nodeItemValue */
            foreach ($nodeValue as $i => $nodeItemValue) {
                if ($nodeItemValue instanceof TemplateType) {
                    continue;
                }

                $cloned->$nodeName[$i] = $nodeItemValue->clone();
            }
        }

        return $cloned;
    }
}
