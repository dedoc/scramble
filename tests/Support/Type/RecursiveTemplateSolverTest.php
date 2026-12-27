<?php

namespace Dedoc\Scramble\Tests\Support\Type;

use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\IntersectionType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\RecursiveTemplateSolver;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;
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

it('constrains inferred arguments by the template bound', function (Type $argument, string $expected) {
    $template = new TemplateType('T', new StringType);

    $result = $this->solver->solve($template, $argument, $template);

    expect($result->toString())->toBe($expected);
})->with([
    'mixed argument' => [new MixedType, 'string'],
    'unknown argument' => [new UnknownType, 'string'],
    'precise argument' => [new LiteralStringType('hello'), 'string(hello)'],
    'overlapping union' => [new Union([new StringType, new NullType]), 'string'],
    'disjoint argument' => [new IntegerType, 'never'],
]);

it('uses the array bound when the entire inferred argument is unknown', function () {
    $template = new TemplateType('T', new ArrayType);

    $result = $this->solver->solve($template, new UnknownType, $template);

    expect($result)->toBeInstanceOf(ArrayType::class)
        ->and($result->toString())->toBe('array<mixed>');
});

it('preserves unknown branches when constraining a union of inferred shapes', function () {
    $template = new TemplateType('T', new ArrayType);
    $argument = new Union([
        new KeyedArrayType([new ArrayItemType_('name', new StringType)]),
        new KeyedArrayType([new ArrayItemType_('id', new IntegerType)]),
        new UnknownType,
    ]);

    $result = $this->solver->solve($template, $argument, $template);

    expect($result->toString())->toBe('array{name: string}|array{id: int}|unknown')
        ->and($argument->toString())->toBe('array{name: string}|array{id: int}|unknown');
});

it('retains the bound when an inferred argument template is substituted later', function () {
    $template = new TemplateType('T', new StringType);
    $argument = new TemplateType('U', new Union([new StringType, new IntegerType]));

    $result = $this->solver->solve($template, $argument, $template);

    expect($result)->toBeInstanceOf(IntersectionType::class)
        ->and($result->isResolvable())->toBeFalse()
        ->and((new TypeWalker)->first($result, fn (Type $type) => $type instanceof TemplateType && $type->name === 'U'))
        ->not->toBeNull();

    $substituted = (new TypeWalker)->map(
        $result,
        fn (Type $type) => $type instanceof TemplateType && $type->name === 'U' ? new MixedType : $type,
    );

    expect($substituted->isResolvable())->toBeTrue()
        ->and($substituted->resolve())->toBeInstanceOf(StringType::class);
});

it('preserves generic arguments when constraining an object to its class bound', function () {
    $template = new TemplateType('T', new ObjectType(Collection::class));
    $argument = new Generic(Collection::class, [new IntegerType, new StringType]);

    $result = $this->solver->solve($template, $argument, $template);

    expect($result)->toBeInstanceOf(Generic::class)
        ->and($result->toString())->toBe($argument->toString());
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
