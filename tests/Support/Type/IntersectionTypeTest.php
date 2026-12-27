<?php

use Dedoc\Scramble\Infer\Services\LateTypeResolvingTypeVisitor;
use Dedoc\Scramble\Support\Type\Contracts\LateResolvingType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\IntersectionType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\TypeTraverser;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\Type\UnknownType;

it('defers intersections with a template in either operand', function () {
    $template = new TemplateType('U', new Union([new StringType, new IntegerType]));
    $constraint = new StringType;

    foreach ([[$template, $constraint], [$constraint, $template]] as [$left, $right]) {
        $intersection = $left->intersect($right);

        expect($intersection)->toBeInstanceOf(IntersectionType::class)
            ->toBeInstanceOf(LateResolvingType::class)
            ->and($intersection->types)->toBe([$left, $right])
            ->and($intersection->isResolvable())->toBeFalse();
    }
});

it('resolves an intersection after template substitution', function (Type $replacement, string $expected) {
    $template = new TemplateType('U', new Union([new StringType, new IntegerType]));
    $intersection = new IntersectionType([$template, new StringType]);

    expect($intersection)->toBeInstanceOf(LateResolvingType::class)
        ->and($intersection->isResolvable())->toBeFalse();

    $substituted = (new TypeWalker)->map(
        $intersection,
        fn (Type $type) => $type === $template ? $replacement : $type,
    );

    expect($substituted->isResolvable())->toBeTrue()
        ->and($substituted->resolve()->toString())->toBe($expected)
        ->and($intersection->types[0])->toBe($template)
        ->and($intersection->isResolvable())->toBeFalse();
})->with([
    'preserves a precise argument' => [new LiteralStringType('hello'), 'string(hello)'],
    'rejects a disjoint argument' => [new IntegerType, 'never'],
    'narrows an overlapping union' => [new Union([new StringType, new IntegerType]), 'string'],
]);

it('resolves nested late intersections from the inside out', function () {
    $inner = new IntersectionType([
        new Union([new StringType, new IntegerType]),
        new StringType,
    ]);
    $outer = (new StringType)->intersect($inner);

    expect($outer)->toBeInstanceOf(IntersectionType::class)
        ->and($outer->isResolvable())->toBeFalse();

    $result = (new TypeTraverser([new LateTypeResolvingTypeVisitor]))->traverse($outer);

    expect($result)->toBeInstanceOf(StringType::class);
});

it('simplifies intersection identities without resolving a template', function () {
    $template = new TemplateType('U', new StringType);

    foreach ([new MixedType, new UnknownType] as $identity) {
        expect($template->intersect($identity))->toBe($template)
            ->and($identity->intersect($template))->toBe($template);
    }

    expect($template->intersect(new NeverType))->toBeInstanceOf(NeverType::class)
        ->and((new NeverType)->intersect($template))->toBeInstanceOf(NeverType::class);
});
