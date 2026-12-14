<?php

use Dedoc\Scramble\Diagnostics\PhpDoc\Pd001RedundantTypeAnnotationDiagnostic;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\NonEmptyArrayType;
use Dedoc\Scramble\Support\Type\NonEmptyStringType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\UnknownType;

beforeEach(function () {
    $this->context = new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig);
    $this->transformer = new TypeTransformer(app(Infer::class), $this->context);
});

it('reports PD001 when @var repeats an inferred type', function () {
    $docNode = PhpDoc::parse('/** @var string */');
    $docNode->setAttribute('sourceClass', Pd001RedundantTypeAnnotationDiagnosticTest_Resource::class);

    $item = new ArrayItemType_('name', new StringType);
    $item->setAttribute('docNode', $docNode);

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all()->sole())
        ->toBeInstanceOf(Pd001RedundantTypeAnnotationDiagnostic::class);
});

it('does not report PD001 when @var adds information', function () {
    $item = new ArrayItemType_('error', new UnknownType);
    $item->setAttribute('docNode', PhpDoc::parse('/** @var array{msg: string, code: int} */'));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all())->toBeEmpty();
});

it('does not report PD001 when @var types array values that are inferred as unknown', function () {
    $inferred = new KeyedArrayType([
        new ArrayItemType_('foo', new UnknownType),
        new ArrayItemType_('bar', new UnknownType),
    ]);

    $item = new ArrayItemType_('payload', $inferred);
    $item->setAttribute('docNode', PhpDoc::parse('/** @var array{foo?: string, bar?: string} */'));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all())->toBeEmpty();
});

it('reports PD001 for @var string on cast-inferred datetimes', function () {
    $inferred = tap(new StringType, fn (StringType $t) => $t->setAttribute('format', 'date-time'));

    $item = new ArrayItemType_('created_at', $inferred);
    $item->setAttribute('docNode', PhpDoc::parse('/** @var string */'));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all()->sole())
        ->toBeInstanceOf(Pd001RedundantTypeAnnotationDiagnostic::class);
});

it('does not report PD001 when @var narrows int to an integer range', function (string $doc, ArrayItemType_ $item) {
    $item->setAttribute('docNode', PhpDoc::parse($doc));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all())->toBeEmpty();
})->with([
    'direct item' => fn () => [
        '/** @var non-negative-int */',
        new ArrayItemType_('weeks', new IntegerType),
    ],
    'array shape item' => fn () => [
        '/** @var array{weeks: int<0, max>, this_week: bool} */',
        new ArrayItemType_('streak', new KeyedArrayType([
            new ArrayItemType_('weeks', new IntegerType),
            new ArrayItemType_('this_week', new BooleanType),
        ])),
    ],
]);

it('does not report PD001 when @var narrows to a non-empty string or array', function (string $doc, ArrayItemType_ $item) {
    $item->setAttribute('docNode', PhpDoc::parse($doc));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all())->toBeEmpty();
})->with([
    'non-empty-string on string' => fn () => [
        '/** @var non-empty-string */',
        new ArrayItemType_('name', new StringType),
    ],
    'non-empty-string on empty literal string' => fn () => [
        '/** @var non-empty-string */',
        new ArrayItemType_('name', new LiteralStringType('')),
    ],
    'non-empty-array<int> on array<int>' => fn () => [
        '/** @var non-empty-array<int> */',
        new ArrayItemType_('values', new ArrayType(new IntegerType)),
    ],
    'non-empty-list<int> on array<int>' => fn () => [
        '/** @var non-empty-list<int> */',
        new ArrayItemType_('ids', new ArrayType(new IntegerType)),
    ],
    'non-empty-array on array' => fn () => [
        '/** @var non-empty-array */',
        new ArrayItemType_('values', new ArrayType),
    ],
    'non-empty-array<string, int> on array<string, int>' => fn () => [
        '/** @var non-empty-array<string, int> */',
        new ArrayItemType_('counts', new ArrayType(new IntegerType, new StringType)),
    ],
    'array<non-empty-string> on array<string>' => fn () => [
        '/** @var array<non-empty-string> */',
        new ArrayItemType_('tags', new ArrayType(new StringType)),
    ],
    'non-empty-array<non-empty-string> on non-empty-array<string>' => fn () => [
        '/** @var non-empty-array<non-empty-string> */',
        new ArrayItemType_('tags', new NonEmptyArrayType(new StringType)),
    ],
    'non-empty-array<string, int> on non-empty-array<int, string>' => fn () => [
        '/** @var non-empty-array<string, int> */',
        new ArrayItemType_('counts', new NonEmptyArrayType(new StringType, new IntegerType)),
    ],
    'non-empty-array<int> on incompatible keyed array' => fn () => [
        '/** @var non-empty-array<int> */',
        new ArrayItemType_('values', new KeyedArrayType([
            new ArrayItemType_('name', new StringType),
        ])),
    ],
    'non-empty-array on empty keyed array' => fn () => [
        '/** @var non-empty-array */',
        new ArrayItemType_('values', new KeyedArrayType([])),
    ],
    'non-empty-array on all-optional keyed array' => fn () => [
        '/** @var non-empty-array */',
        new ArrayItemType_('values', new KeyedArrayType([
            new ArrayItemType_('a', new IntegerType, isOptional: true),
        ])),
    ],
    'array shape with non-empty-string' => fn () => [
        '/** @var array{name: non-empty-string} */',
        new ArrayItemType_('payload', new KeyedArrayType([
            new ArrayItemType_('name', new StringType),
        ])),
    ],
]);

it('reports PD001 when @var repeats or widens an already non-empty type', function (string $doc, ArrayItemType_ $item) {
    $item->setAttribute('docNode', PhpDoc::parse($doc));

    $this->transformer->transform($item);

    expect($this->context->diagnostics->all()->sole())
        ->toBeInstanceOf(Pd001RedundantTypeAnnotationDiagnostic::class);
})->with([
    'string on non-empty-string' => fn () => [
        '/** @var string */',
        new ArrayItemType_('name', new NonEmptyStringType),
    ],
    'non-empty-string on non-empty-string' => fn () => [
        '/** @var non-empty-string */',
        new ArrayItemType_('name', new NonEmptyStringType),
    ],
    'non-empty-string on non-empty literal string' => fn () => [
        '/** @var non-empty-string */',
        new ArrayItemType_('name', new LiteralStringType('foo')),
    ],
    'array on non-empty-array' => fn () => [
        '/** @var array */',
        new ArrayItemType_('values', new NonEmptyArrayType),
    ],
    'array<int> on non-empty-array<int>' => fn () => [
        '/** @var array<int> */',
        new ArrayItemType_('values', new NonEmptyArrayType(new IntegerType)),
    ],
    'non-empty-array<string, int> on non-empty keyed array' => fn () => [
        '/** @var non-empty-array<string, int> */',
        new ArrayItemType_('values', new KeyedArrayType([
            new ArrayItemType_('id', new IntegerType),
        ])),
    ],
    'non-empty-array on non-empty list keyed array' => fn () => [
        '/** @var non-empty-array */',
        new ArrayItemType_('values', new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
        ])),
    ],
]);

class Pd001RedundantTypeAnnotationDiagnosticTest_Resource {}
