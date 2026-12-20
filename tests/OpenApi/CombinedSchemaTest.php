<?php

namespace Dedoc\Scramble\Tests\OpenApi;

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\Combined\AllOf;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\PhpDoc;

it('serializes nullable allOf with an explicit null branch', function (OpenApiVersion $version, array $expected) {
    $type = (new AllOf)
        ->setItems([new StringType, new IntegerType])
        ->nullable(true);

    expect(serializeAsVersion($type, $version))->toBe($expected);
})->with([
    [OpenApiVersion::V3_1, [
        'anyOf' => [
            ['allOf' => [['type' => 'string'], ['type' => 'integer']]],
            ['type' => 'null'],
        ],
    ]],
    [OpenApiVersion::V3_2, [
        'anyOf' => [
            ['allOf' => [['type' => 'string'], ['type' => 'integer']]],
            ['type' => 'null'],
        ],
    ]],
]);

it('serializes nullable anyOf with an explicit null branch', function (OpenApiVersion $version, array $expected) {
    $type = (new AnyOf)
        ->setItems([
            (new ObjectType)->addProperty('name', new StringType),
            (new ObjectType)->addProperty('count', new IntegerType),
        ])
        ->nullable(true);

    expect(serializeAsVersion($type, $version))->toBe($expected);
})->with([
    [OpenApiVersion::V3_1, [
        'anyOf' => [
            ['anyOf' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
            ]],
            ['type' => 'null'],
        ],
    ]],
    [OpenApiVersion::V3_2, [
        'anyOf' => [
            ['anyOf' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
            ]],
            ['type' => 'null'],
        ],
    ]],
]);

it('keeps non-nullable combined schemas unchanged', function () {
    $allOf = (new AllOf)->setItems([new StringType, new IntegerType]);
    $anyOf = (new AnyOf)->setItems([new StringType, new IntegerType]);

    expect(serializeAsVersion($allOf, OpenApiVersion::V3_1))->toBe([
        'allOf' => [['type' => 'string'], ['type' => 'integer']],
    ])->and(serializeAsVersion($allOf, OpenApiVersion::V3_2))->toBe([
        'allOf' => [['type' => 'string'], ['type' => 'integer']],
    ])->and(serializeAsVersion($anyOf, OpenApiVersion::V3_1))->toBe([
        'type' => ['string', 'integer'],
    ])->and(serializeAsVersion($anyOf, OpenApiVersion::V3_2))->toBe([
        'type' => ['string', 'integer'],
    ]);
});

it('serializes nullable combined schemas when nested in arrays and objects', function () {
    $type = (new ObjectType)
        ->addProperty('pair', (new AllOf)
            ->setItems([new ObjectType, new ObjectType])
            ->nullable(true))
        ->addProperty('items', (new ArrayType)->setItems(
            (new AnyOf)
                ->setItems([
                    (new ObjectType)->addProperty('name', new StringType),
                    (new ObjectType)->addProperty('count', new IntegerType),
                ])
                ->nullable(true)
        ));

    expect($type->toArray())->toBe([
        'type' => 'object',
        'properties' => [
            'pair' => [
                'anyOf' => [
                    ['allOf' => [['type' => 'object'], ['type' => 'object']]],
                    ['type' => 'null'],
                ],
            ],
            'items' => [
                'type' => 'array',
                'items' => [
                    'anyOf' => [
                        ['anyOf' => [
                            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                            ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
                        ]],
                        ['type' => 'null'],
                    ],
                ],
            ],
        ],
    ]);
});

it('documents nullable intersection in keyed arrays as nullable allOf', function () {
    $docNode = PhpDoc::parse('/** @var array{pair: (NullableAllOfA&NullableAllOfB)|null} */');
    $type = PhpDocTypeHelper::toType($docNode->getVarTagValues()[0]->type);
    $transformer = app(TypeTransformer::class, [
        'context' => new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig),
    ]);

    expect($transformer->transform($type)->toArray()['properties']['pair'])->toBe([
        'anyOf' => [
            ['allOf' => [['type' => 'object'], ['type' => 'object']]],
            ['type' => 'null'],
        ],
    ]);
});

interface NullableAllOfA {}

interface NullableAllOfB {}
