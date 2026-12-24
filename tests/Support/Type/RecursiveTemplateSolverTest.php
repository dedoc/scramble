<?php

namespace Dedoc\Scramble\Tests\Support\Type;

use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\RecursiveTemplateSolver;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Support\Collection;

beforeEach(function () {
    $this->solver = new RecursiveTemplateSolver;
});

it('finds simplest type', function () {
    $foundType = $this->solver->solve(
        $t = new TemplateType('T'),
        new IntegerType,
        $t,
    );

    expect($foundType->toString())->toBe('int');
});

it('finds union type', function () {
    $foundType = $this->solver->solve(
        new Union([
            $t = new TemplateType('T'),
            new TemplateType('G'),
        ]),
        new Union([
            new IntegerType,
            new StringType,
        ]),
        $t,
    );

    expect($foundType->toString())->toBe('int|string');
});

it('finds generic type', function () {
    $foundType = $this->solver->solve(
        new Union([
            new Generic('A', [new IntegerType, $t = new TemplateType('T')]),
            new Generic(Collection::class, [new IntegerType, $t]),
        ]),
        new Generic(Collection::class, [new IntegerType, new IntegerType]),
        $t,
    );

    expect($foundType->toString())->toBe('int');
});

it('finds structural matching type with generics', function () {
    $foundType = $this->solver->solve(
        new Union([
            $t = new TemplateType('T'),
            new Generic(Collection::class, [new IntegerType, $t]),
        ]),
        new Generic(Collection::class, [new IntegerType, new IntegerType]),
        $t,
    );

    expect($foundType->toString())->toBe('int');
});

it('finds structural matching type with callables', function () {
    $foundType = $this->solver->solve(
        new Union([
            $t = new TemplateType('T'),
            new FunctionType('{}', [], $t),
        ]),
        new FunctionType('{}', [], new IntegerType),
        $t,
    );

    expect($foundType->toString())->toBe('int');
});

it('finds structural matching type with arrays and iterables', function () {
    $foundType = $this->solver->solve(
        new Generic('iterable', [new IntegerType, $t = new TemplateType('T')]),
        new ArrayType(new LiteralIntegerType(42)),
        $t,
    );

    expect($foundType->toString())->toBe('int(42)');
});

it('excludes null from a nullable template solution', function (array $parameterOrder, array $argumentTypes, string $expectedType) {
    $t = new TemplateType('T');
    $parameterTypes = ['T' => $t, 'null' => new NullType];
    $parameter = new Union(array_map(fn (string $name) => $parameterTypes[$name], $parameterOrder));
    $argument = new Union($argumentTypes);

    expect($this->solver->solve($parameter, $argument, $t)->toString())->toBe($expectedType)
        ->and($this->solver->solve(
            new FunctionType('{}', [], $parameter),
            new FunctionType('{}', [], $argument),
            $t,
        )->toString())->toBe($expectedType)
        ->and($this->solver->solve(
            new ArrayType($parameter),
            new ArrayType($argument),
            $t,
        )->toString())->toBe($expectedType);
})->with([
    'null last' => [['T', 'null'], [new StringType, new NullType], 'string'],
    'null first in argument' => [['T', 'null'], [new NullType, new StringType], 'string'],
    'null first in parameter' => [['null', 'T'], [new StringType, new NullType], 'string'],
    'several types' => [['T', 'null'], [new IntegerType, new StringType, new NullType], 'int|string'],
]);

it('does not solve a template when other parameter types cover the argument', function () {
    $foundType = $this->solver->solve(
        new Union([$t = new TemplateType('T'), new StringType, new NullType]),
        new Union([new StringType, new NullType]),
        $t,
    );

    expect($foundType)->toBeNull();
});
