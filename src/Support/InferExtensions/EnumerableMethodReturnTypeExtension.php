<?php

namespace Dedoc\Scramble\Support\InferExtensions;

use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Infer\Scope\Scope;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Enumerable;

class EnumerableMethodReturnTypeExtension implements MethodReturnTypeExtension
{
    public function shouldHandle(ObjectType $type): bool
    {
        return $type->isInstanceOf(Enumerable::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        return match ($event->getName()) {
            'toArray' => $this->getToArrayReturnType($event),
            default => null,
        };
    }

    /**
     * Laravel annotates the items as `mixed`, as they are converted to arrays when they are `Arrayable`.
     *
     * @see \Illuminate\Support\Traits\EnumeratesValues::toArray
     */
    private function getToArrayReturnType(MethodCallEvent $event): ?Type
    {
        $itemsType = $this->callMethod($event->getInstance(), 'all', $event->scope);

        if (! $itemsType instanceof ArrayType) {
            return null;
        }

        return new ArrayType(
            value: $this->getItemToArrayType($itemsType->value, $event->scope),
            key: $itemsType->key,
        );
    }

    private function getItemToArrayType(Type $type, Scope $scope): Type
    {
        if ($type instanceof Union) {
            return Union::wrap(array_map(
                fn (Type $type) => $this->getItemToArrayType($type, $scope),
                $type->types,
            ));
        }

        if ($type->isInstanceOf(Arrayable::class)) {
            $type = $this->callMethod($type, 'toArray', $scope);
        }

        return $type instanceof UnknownType || $type instanceof TemplateType ? new MixedType : $type;
    }

    private function callMethod(Type $type, string $method, Scope $scope): Type
    {
        return ReferenceTypeResolver::getInstance()->resolve(
            $scope,
            new MethodCallReferenceType($type, $method, arguments: []),
        );
    }
}
