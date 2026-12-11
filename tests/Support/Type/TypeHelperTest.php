<?php

namespace Dedoc\Scramble\Tests\Support\Type;

use Dedoc\Scramble\Support\Type\TypeHelper;
use Dedoc\Scramble\Tests\Support\Type\Files\NativeBooleanLiteralTypes;
use PhpParser\Node;
use ReflectionClass;

test('create type from value', function ($value, string $expectedType) {
    $type = TypeHelper::createTypeFromValue($value);

    expect($type->toString())->toBe($expectedType);
})->with([
    [1, 'int(1)'],
    ['foo', 'string(foo)'],
    [[1, 2, 3], 'list{int(1), int(2), int(3)}'],
]);

test('create type from enum value', function () {
    $type = TypeHelper::createTypeFromValue([
        Foo_TypeHelperTest::Foo,
        Foo_TypeHelperTest::Bar,
    ]);

    expect($type->toString())->toBe('list{Dedoc\Scramble\Tests\Support\Type\Foo_TypeHelperTest::Foo, Dedoc\Scramble\Tests\Support\Type\Foo_TypeHelperTest::Bar}');
});

test('create type from type node', function ($node, string $expectedType) {
    $type = TypeHelper::createTypeFromTypeNode($node);

    expect($type->toString())->toBe($expectedType);
})->with([
    [new Node\Identifier('int'), 'int'],
    [new Node\Identifier('string'), 'string'],
    [new Node\Identifier('bool'), 'boolean'],
    [new Node\Identifier('true'), 'boolean(true)'],
    [new Node\Identifier('false'), 'boolean(false)'],
    [new Node\Identifier('float'), 'float'],
    [new Node\Identifier('array'), 'array<mixed>'],
    [new Node\Identifier('null'), 'null'],
    [new Node\Name('App\\Models\\User'), 'App\\Models\\User'],
    [new Node\NullableType(new Node\Identifier('string')), 'null|string'],
    [new Node\UnionType([
        new Node\Identifier('int'),
        new Node\Identifier('string'),
        new Node\Identifier('null'),
    ]), 'int|string|null'],
]);

test('create type from reflection type', function (string $property, string $expectedType) {
    $reflectionProperty = (new ReflectionClass(ReflectionTypes_TypeHelperTest::class))->getProperty($property);
    $type = TypeHelper::createTypeFromReflectionType($reflectionProperty->getType());

    expect($type->toString())->toBe($expectedType);
})->with([
    'bool' => ['boolProp', 'boolean'],
    'string|false' => ['stringOrFalseProp', 'string|boolean(false)'],
    'int|false' => ['intOrFalseProp', 'int|boolean(false)'],
]);

test('create type from standalone true and false reflection types', function (string $property, string $expectedType) {
    require_once __DIR__.'/Files/NativeBooleanLiteralTypes.php';

    $reflectionProperty = (new ReflectionClass(NativeBooleanLiteralTypes::class))->getProperty($property);
    $type = TypeHelper::createTypeFromReflectionType($reflectionProperty->getType());

    expect($type->toString())->toBe($expectedType);
})->with([
    'true' => ['trueProp', 'boolean(true)'],
    'false' => ['falseProp', 'boolean(false)'],
    'nullable true' => ['nullableTrueProp', 'null|boolean(true)'],
    'nullable false' => ['nullableFalseProp', 'null|boolean(false)'],
])->skip(PHP_VERSION_ID < 80200, 'Standalone true and false types require PHP 8.2');

enum Foo_TypeHelperTest: string
{
    case Foo = 'f';
    case Bar = 'b';
}

class ReflectionTypes_TypeHelperTest
{
    public bool $boolProp = true;

    public string|false $stringOrFalseProp = 'x';

    public int|false $intOrFalseProp = 0;
}
