<?php

use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;

it('intersects overlapping unions', function () {
    $left = new Union([new StringType, new IntegerType]);
    $right = new Union([new StringType, new NullType]);

    expect($left->intersect($right))->toBeInstanceOf(StringType::class)
        ->and($right->intersect($left))->toBeInstanceOf(StringType::class);
});

it('returns never when a union has no intersecting members', function () {
    $union = new Union([new StringType, new IntegerType]);
    $null = new NullType;

    expect($union->intersect($null))->toBeInstanceOf(NeverType::class)
        ->and($null->intersect($union))->toBeInstanceOf(NeverType::class);
});

it('intersects unknown symmetrically', function () {
    $unknown = new UnknownType;
    $string = new StringType;

    expect($unknown->intersect($string))->toBe($string)
        ->and($string->intersect($unknown))->toBe($string);
});

it('preserves a template already contained by the intersected constraint', function () {
    $template = new TemplateType('U', new StringType);
    $constraint = new Union([new StringType, new IntegerType]);

    expect($template->intersect($constraint))->toBe($template)
        ->and($constraint->intersect($template))->toBe($template);
});

it('intersects an analyzed object with its matching class bound', function () {
    $bound = new ObjectType('InferredBox');
    $argument = new Generic('InferredBox', [new StringType]);

    expect($bound->intersect($argument))->toBe($argument);
});

it('uses reverse acceptance when intersecting a closure signature', function (string $boundName) {
    $bound = new ObjectType($boundName);
    $argument = new FunctionType('closure', returnType: new LiteralStringType('hello'));

    expect($bound->intersect($argument))->toBe($argument)
        ->and($argument->intersect($bound))->toBe($argument);
})->with([Closure::class, 'callable']);

it('keeps template identities when cloning child nodes', function () {
    $template = new TemplateType('T');
    $type = new Union([$template, new ObjectType('Example')]);

    $cloned = $type->clone();

    expect($cloned)->not->toBe($type)
        ->and($cloned->types[0])->toBe($template)
        ->and($cloned->types[1])->not->toBe($type->types[1]);
});

it('uses separate clones for independent cloning operations', function () {
    $type = new Union([new ObjectType('Example')]);

    $first = $type->clone();
    $second = $type->clone();

    expect($first)->not->toBe($second)
        ->and($first->types[0])->not->toBe($second->types[0]);
});
