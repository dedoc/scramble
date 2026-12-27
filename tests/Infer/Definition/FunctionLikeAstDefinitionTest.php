<?php

namespace Dedoc\Scramble\Tests\Infer\Definition;

use Dedoc\Scramble\Infer\Definition\FunctionLikeAstDefinition;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Reflector\MethodReflector;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Tests\TestUtils;

test('prefers return declaration type if inferred is not compatible', function () {
    $def = TestUtils::buildAstFunctionDefinition(
        MethodReflector::make(Foo_FunctionLikeAstDefinitionTest::class, 'foo'),
    );

    expect($def->getReturnType()->toString())->toBe('int');
});

test('prefers return phpdoc type if inferred is not compatible', function () {
    $def = TestUtils::buildAstFunctionDefinition(
        MethodReflector::make(Foo_FunctionLikeAstDefinitionTest::class, 'bar'),
    );

    expect($def->getReturnType()->toString())->toBe('int');
});

test('prefers scramble-return type even if inferred is concrete', function () {
    $def = TestUtils::buildAstFunctionDefinition(
        MethodReflector::make(Foo_FunctionLikeAstDefinitionTest::class, 'baz'),
    );

    expect($def->getReturnType()->toString())->toBe('int');
});

test('prefers nested array phpdoc over coarse array inference', function () {
    $def = TestUtils::buildAstFunctionDefinition(
        MethodReflector::make(Foo_FunctionLikeAstDefinitionTest::class, 'seats'),
    );
    $def->type->setReturnType(ReferenceTypeResolver::getInstance()->resolve($def->getScope(), $def->getInferredReturnType()));

    expect($def->getInferredReturnType()->toString())->toBe('array<mixed>')
        ->and($def->getReturnType()->toString())->toBe('array<array<string>>');
});

test('preserves inferred array shapes containing unknown fields', function () {
    $def = TestUtils::buildAstFunctionDefinition(
        MethodReflector::make(Foo_FunctionLikeAstDefinitionTest::class, 'resource'),
    );
    $def->type->setReturnType(ReferenceTypeResolver::getInstance()->resolve($def->getScope(), $def->getInferredReturnType()));

    expect($def->getReturnType()->toString())->toBe('array{id: unknown, name: string(name)}');
});

test('only replaces coarse inferred arrays with typed array declarations', function (string $declared, string $inferred, bool $keepInferred) {
    $declared = TestUtils::parseType($declared);
    $inferred = TestUtils::parseType($inferred);
    $def = new FunctionLikeAstDefinition(new FunctionType('test', returnType: $inferred));
    $def->setDeclarationDefinition(new FunctionLikeDefinition(new FunctionType('test', returnType: $declared)));

    expect($def->getReturnType())->toBe($keepInferred ? $inferred : $declared);
})->with([
    'typed phpdoc beats mixed items' => ['string[]', 'array', false],
    'typed map phpdoc beats an empty list' => ['array<string, string>', 'array{}', false],
    'typed map phpdoc beats mixed map items' => ['array<string, string>', 'array<string, mixed>', false],
    'map phpdoc beats coarse list inference' => ['array<string, mixed>', 'array', false],
    'map phpdoc keeps literal keys' => ['array<string, string>', 'array{mode: string}', true],
    'plain array keeps coarse inference' => ['array', 'array', true],
    'plain array keeps an empty list' => ['array', 'array{}', true],
    'typed phpdoc keeps a nested list' => ['string[][]', 'array{array{string}}', true],
    'typed phpdoc keeps a literal' => ['string[]', "array{'seat'}", true],
    'typed phpdoc keeps typed inference' => ['string[]', 'string[]', true],
]);

test('checks object acceptance using represented class hierarchy', function () {
    $builder = new ObjectType(Builder_FunctionLikeAstDefinitionTest::class);
    $customBuilder = new ObjectType(CustomBuilder_FunctionLikeAstDefinitionTest::class);

    expect($customBuilder->acceptedBy($builder))->toBeTrue()
        ->and($builder->acceptedBy($customBuilder))->toBeFalse();
});

class Builder_FunctionLikeAstDefinitionTest {}

class CustomBuilder_FunctionLikeAstDefinitionTest extends Builder_FunctionLikeAstDefinitionTest {}

class Foo_FunctionLikeAstDefinitionTest
{
    /**
     * @return string[][]
     */
    public function seats(int $position): array
    {
        $seatUids = array_fill(0, 3, []);
        $seatUids[$position] = ['seat'];

        return $seatUids;
    }

    public function resource(): array
    {
        return ['id' => unk(), 'name' => 'name'];
    }

    public function foo(): int
    {
        return unk();
    }

    /**
     * @return int
     */
    public function bar()
    {
        return unk();
    }

    /**
     * @scramble-return int
     */
    public function baz()
    {
        return 42;
    }
}
