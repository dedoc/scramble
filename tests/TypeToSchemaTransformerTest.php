<?php

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\ClassBasedReference;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\FloatType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralFloatType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\AnonymousResourceCollectionTypeToSchema;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\CarbonInterfaceToSchema;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\EnumToSchema;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\JsonResourceTypeToSchema;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\PlainObjectToSchema;
use Dedoc\Scramble\Tests\Files\SamplePostModel;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\JsonResource;

beforeEach(function () {
    $this->context = new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig);
});

it('transforms unsealed object types', function (KeyedArrayType $type, array $expected) {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);

    expect($transformer->transform($type)->toArray())->toEqual($expected);
})->with([
    'integer additional properties without known properties' => [new KeyedArrayType(
        isList: false,
        unsealed: new ArrayType(value: new IntegerType, key: new StringType),
    ), [
        'type' => 'object',
        'additionalProperties' => ['type' => 'integer'],
    ]],
    'known property retains its type' => [new KeyedArrayType([
        new ArrayItemType_('id', new IntegerType),
    ], unsealed: new ArrayType(value: new StringType, key: new StringType)), [
        'type' => 'object',
        'properties' => ['id' => ['type' => 'integer']],
        'required' => ['id'],
        'additionalProperties' => ['type' => 'string'],
    ]],
    'optional property stays optional' => [new KeyedArrayType([
        new ArrayItemType_('id', new IntegerType),
        new ArrayItemType_('name', new StringType, isOptional: true),
    ], unsealed: new ArrayType(value: new BooleanType, key: new StringType)), [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'integer'],
            'name' => ['type' => 'string'],
        ],
        'required' => ['id'],
        'additionalProperties' => ['type' => 'boolean'],
    ]],
    'unconstrained additional properties' => [new KeyedArrayType([
        new ArrayItemType_('id', new IntegerType),
    ], unsealed: new ArrayType(value: new MixedType, key: new StringType)), [
        'type' => 'object',
        'properties' => ['id' => ['type' => 'integer']],
        'required' => ['id'],
        'additionalProperties' => (object) [],
    ]],
]);

it('transforms simple types', function ($type, $openApiArrayed) {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect(json_encode($transformer->transform($type)->toArray()))->toBe(json_encode($openApiArrayed));
})->with([
    [new IntegerType, ['type' => 'integer']],
    [new StringType, ['type' => 'string']],
    [new LiteralStringType('wow'), ['type' => 'string', 'const' => 'wow']],
    [new LiteralFloatType(157.50), ['type' => 'number', 'const' => 157.5]],
    [new BooleanType, ['type' => 'boolean']],
    [new MixedType, (object) []],
    [new ArrayType(value: new StringType), ['type' => 'array', 'items' => ['type' => 'string']]],
    [new KeyedArrayType([
        new ArrayItemType_('key', new IntegerType),
        new ArrayItemType_('optional_key', new IntegerType, true),
    ]), [
        'type' => 'object',
        'properties' => [
            'key' => ['type' => 'integer'],
            'optional_key' => ['type' => 'integer'],
        ],
        'required' => ['key'],
    ]],
    [new KeyedArrayType([
        new ArrayItemType_(
            key: null,
            value: new ArrayType(value: new MixedType),
            shouldUnpack: true,
        ),
        new ArrayItemType_('note', new LiteralStringType('flat')),
    ]), [
        'type' => 'object',
        'properties' => [
            'note' => ['type' => 'string', 'const' => 'flat'],
        ],
        'required' => ['note'],
        'additionalProperties' => (object) [],
    ]],
    [new KeyedArrayType([
        new ArrayItemType_('note', new LiteralStringType('flat')),
        new ArrayItemType_(null, new IntegerType),
    ]), [
        'type' => 'object',
        'properties' => [
            'note' => ['type' => 'string', 'const' => 'flat'],
            '0' => ['type' => 'integer'],
        ],
        'required' => ['note', '0'],
    ]],
    [new KeyedArrayType([
        new ArrayItemType_('note', new LiteralStringType('flat')),
        new ArrayItemType_(
            key: null,
            value: new ArrayType(value: new StringType),
            shouldUnpack: true,
        ),
        new ArrayItemType_(null, new IntegerType),
    ]), [
        'type' => 'object',
        'properties' => [
            'note' => ['type' => 'string', 'const' => 'flat'],
        ],
        'required' => ['note'],
        'additionalProperties' => ['type' => ['string', 'integer']],
    ]],
    [new KeyedArrayType([
        new ArrayItemType_('note', new LiteralStringType('flat')),
        new ArrayItemType_(
            key: null,
            value: new ArrayType(value: new IntegerType, key: new StringType),
            shouldUnpack: true,
        ),
    ]), [
        'type' => 'object',
        'properties' => [
            'note' => [
                'anyOf' => [
                    ['type' => 'string', 'const' => 'flat'],
                    ['type' => 'integer'],
                ],
            ],
        ],
        'required' => ['note'],
        'additionalProperties' => ['type' => 'integer'],
    ]],
    [new KeyedArrayType([
        new ArrayItemType_(null, new IntegerType),
        new ArrayItemType_(null, new IntegerType),
        new ArrayItemType_(null, new IntegerType),
    ]), [
        'type' => 'array',
        'prefixItems' => [
            ['type' => 'integer'],
            ['type' => 'integer'],
            ['type' => 'integer'],
        ],
        'minItems' => 3,
        'maxItems' => 3,
    ]],
]);

it('transforms nullable unions', function ($type, $openApiArrayed) {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect(json_encode($transformer->transform($type)->toArray()))->toBe(json_encode($openApiArrayed));
})->with([
    [Union::wrap([
        new LiteralStringType('idle'),
        new LiteralStringType('charging'),
        new LiteralStringType('discharging'),
        new NullType,
    ]), ['type' => ['string', 'null'], 'enum' => ['idle', 'charging', 'discharging', null]]],
]);

it('transforms unions containing only type constraints into a type array', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect($transformer->transform(new Union([
        new IntegerType,
        new FloatType,
        new StringType,
    ]))->toArray())->toBe([
        'type' => ['number', 'string'],
    ]);
});

it('transforms unsealed list types', function (KeyedArrayType $type, array $expected) {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);

    expect($transformer->transform($type)->toArray())->toEqual($expected);
})->with([
    'homogeneous additional items' => [new KeyedArrayType(unsealed: new ArrayType(value: new IntegerType)), [
        'type' => 'array',
        'items' => ['type' => 'integer'],
    ]],
    'fixed prefix and required tail position' => [new KeyedArrayType([
        new ArrayItemType_(null, new LiteralStringType('start')),
        new ArrayItemType_(null, new Union([new IntegerType, new StringType])),
    ], unsealed: new ArrayType(value: new Union([new IntegerType, new StringType]))), [
        'type' => 'array',
        'items' => ['type' => ['integer', 'string']],
        'prefixItems' => [
            ['type' => 'string', 'const' => 'start'],
            ['type' => ['integer', 'string']],
        ],
        'minItems' => 2,
    ]],
    'unconstrained additional items' => [new KeyedArrayType(unsealed: new ArrayType(value: new MixedType)), [
        'type' => 'array',
        'items' => (object) [],
    ]],
]);

it('treats an unconstrained array as a plain type in a union', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect($transformer->transform(new Union([
        new ArrayType(value: new MixedType),
        new StringType,
    ]))->toArray())->toBe([
        'type' => ['array', 'string'],
    ]);
});

it('unwraps a collapsed union containing one resulting type', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect($transformer->transform(new Union([
        new IntegerType,
        new FloatType,
    ]))->toArray())->toBe([
        'type' => 'number',
    ]);
});

it('keeps anyOf when a union schema contains constraints besides type', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect($transformer->transform(new Union([
        new LiteralStringType('pending'),
        new IntegerType,
    ]))->toArray())->toBe([
        'anyOf' => [
            ['type' => 'integer'],
            ['type' => 'string', 'enum' => ['pending']],
        ],
    ]);
});

it('documents a union of string, concatenated string, and null as a nullable string', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(NullableConcatenatedName_Resource::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/NullableConcatenatedName_Resource',
    ]);

    expect($this->context->openApi->components->getSchema(NullableConcatenatedName_Resource::class)->toArray()['properties']['name'])->toBe([
        'type' => ['string', 'null'],
    ]);
});

it('accounts for hidden items when assigning implicit numeric keys', function () {
    $hiddenItem = new ArrayItemType_(null, new IntegerType);
    $hiddenItem->setAttribute('docNode', PhpDoc::parse('/** @hidden */'));

    $type = new KeyedArrayType([
        new ArrayItemType_('note', new LiteralStringType('flat')),
        $hiddenItem,
        new ArrayItemType_(null, new StringType),
    ]);

    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    expect($transformer->transform($type)->toArray())->toBe([
        'type' => 'object',
        'properties' => [
            'note' => ['type' => 'string', 'const' => 'flat'],
            1 => ['type' => 'string'],
        ],
        'required' => ['note', '1'],
    ]);
});

it('gets json resource type', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(ComplexTypeHandlersTest_SampleType::class);

    assertMatchesSnapshot($extension->toSchema($type)->resolve()->toArray());
});

it('gets enum with values type', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(StatusTwo::class);

    assertMatchesSnapshot($extension->toSchema($type)->toArray());
});

it('gets enum with values type and description', function () {
    config()->set('scramble.enum_cases_description_strategy', 'description');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(StatusThree::class);

    expect($extension->toSchema($type)->toArray()['description'])
        ->toBe(<<<'EOF'
| |
|---|
| `draft` <br/> Drafts are the posts that are not visible by visitors. |
| `published` <br/> Published posts are visible to visitors. |
| `archived` <br/> Archived posts are not visible to visitors. |
EOF);
});

it('gets enum with its description and cases description (#922)', function () {
    config()->set('scramble.enum_cases_description_strategy', 'description');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(StatusFour::class);

    expect($extension->toSchema($type)->toArray()['description'])
        ->toBe(<<<'EOF'
Description for StatusFour.
| |
|---|
| `draft` <br/> Drafts are the posts that are not visible by visitors. |
EOF);
});

it('preserves enum cases description but overrides the enum schema description when used in object (#922)', function () {
    config()->set('scramble.enum_cases_description_strategy', 'description');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);

    $type = getStatementType(<<<'EOF'
[
    /**
     * Override for StatusFour.
     * @var StatusFour
     */
    'a' => unknown(),
]
EOF);

    expect($transformer->transform($type)->toArray()['properties']['a']['description'])
        ->toBe(<<<'EOF'
Override for StatusFour.
| |
|---|
| `draft` <br/> Drafts are the posts that are not visible by visitors. |
EOF);
});

it('gets enum with values type and description with extensions', function () {
    config()->set('scramble.enum_cases_description_strategy', 'extension');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(StatusThree::class);

    expect($extension->toSchema($type)->toArray()['x-enumDescriptions'])
        ->toBe([
            'draft' => 'Drafts are the posts that are not visible by visitors.',
            'published' => 'Published posts are visible to visitors.',
            'archived' => 'Archived posts are not visible to visitors.',
        ]);
});

it('generates descriptions for enum cases without PHPDoc using the configured strategy', function (string $casesAutoDescriptionStrategy, array $result) {
    config()->set('scramble.enum_cases_description_strategy', 'extension');
    config()->set('scramble.enum_cases_auto_description_strategy', $casesAutoDescriptionStrategy);

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(CompanySize::class);

    expect($extension->toSchema($type)->toArray()['x-enumDescriptions'])->toBe($result);
})->with([
    [
        'title',
        [
            1 => 'A company of one.',
            '2-10' => 'Small Company',
            '11-50' => 'Medium Sized Business',
            '51+' => 'Large Enterprise',
            'zero' => 'Small 0',
            'http' => 'Http Status',
        ],
    ],
    [
        'sentence',
        [
            1 => 'A company of one.',
            '2-10' => 'Small company',
            '11-50' => 'Medium sized business',
            '51+' => 'Large enterprise',
            'zero' => 'Small 0',
            'http' => 'Http status',
        ],
    ],
    [
        'as_is',
        [
            1 => 'A company of one.',
            '2-10' => 'smallCompany',
            '11-50' => 'Medium_Sized_Business',
            '51+' => 'LARGE_ENTERPRISE',
            'zero' => 'SMALL_0',
            'http' => 'HTTPStatus',
        ],
    ],
]);

enum CompanySize: string
{
    /** A company of one. */
    case single_person = '1';
    case smallCompany = '2-10';
    case Medium_Sized_Business = '11-50';
    case LARGE_ENTERPRISE = '51+';
    case SMALL_0 = 'zero';
    case HTTPStatus = 'http';
}

it('gets enum with values type and names as varnames with extensions', function () {
    config()->set('scramble.enum_cases_names_strategy', 'varnames');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(InvalidEnumValues::class);

    expect($extension->toSchema($type)->toArray()['x-enum-varnames'])
        ->toBe([
            'PLUS',
            'MINUS',
            'ONE',
        ]);
});

it('gets enum with values type without names with extensions', function () {
    config()->set('scramble.enum_cases_names_strategy', false);

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(InvalidEnumValues::class);

    expect(array_keys($extension->toSchema($type)->toArray()))
        ->not()
        ->toContain('x-enumNames', 'x-enum-varnames');
});

it('gets enum with values type and names as enumNames with extensions', function () {
    config()->set('scramble.enum_cases_names_strategy', 'names');

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(InvalidEnumValues::class);

    expect($extension->toSchema($type)->toArray()['x-enumNames'])
        ->toBe([
            'PLUS',
            'MINUS',
            'ONE',
        ]);
});

it('gets enum with values type and description without cases', function () {
    config()->set('scramble.enum_cases_description_strategy', false);

    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [EnumToSchema::class]);
    $extension = new EnumToSchema($infer, $transformer, $this->context->openApi->components);

    $type = new ObjectType(StatusThree::class);

    expect($extension->toSchema($type)->toArray())
        ->toBe([
            'type' => 'string',
            'enum' => ['draft', 'published', 'archived'],
        ]);
});

it('gets json resource type with nested merges', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(ComplexTypeHandlersWithNestedTest_SampleType::class);

    assertMatchesSnapshot($extension->toSchema($type)->resolve()->toArray());
});

it('gets json resource type with when', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(ComplexTypeHandlersWithWhen_SampleType::class);

    assertMatchesSnapshot($extension->toSchema($type)->resolve()->toArray());
});

it('keeps a when value optional when its array item has a var annotation', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $schema = $extension
        ->toSchema(new ObjectType(ComplexTypeHandlersWithAnnotatedWhen_SampleType::class))
        ->resolve()
        ->toArray();

    expect($schema['properties'])->toBe([
        'required_prop' => ['type' => 'integer'],
        'conditional_prop' => ['type' => 'boolean'],
    ])->and($schema['required'] ?? [])
        ->toBe(['required_prop']);
});

it('gets json resource type with when loaded', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [
        JsonResourceTypeToSchema::class,
        AnonymousResourceCollectionTypeToSchema::class,
    ]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(ComplexTypeHandlersWithWhenLoaded_SampleType::class);

    assertMatchesSnapshot($extension->toSchema($type)->resolve()->toArray());
});

it('keeps resources made from nullable loaded relations nullable', function (string $resourceClass, string $property) {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [
        JsonResourceTypeToSchema::class,
    ]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $schema = $extension
        ->toSchema(new ObjectType($resourceClass))
        ->resolve()
        ->toArray();

    expect($schema['properties'][$property])->toBe([
        'anyOf' => [
            ['$ref' => '#/components/schemas/ComplexTypeHandlersWithWhen_SampleType'],
            ['type' => 'null'],
        ],
    ])->and($schema['required'] ?? [])->not->toContain($property);
})->with([
    'belongsTo with make' => [ComplexTypeHandlersWithNullableWhenLoaded_SampleType::class, 'submitted_by'],
    'belongsTo with new' => [ComplexTypeHandlersWithNullableWhenLoaded_SampleType::class, 'submitted_by_new'],
    'hasOne with make' => [ComplexTypeHandlersWithNullableHasOneWhenLoaded_SampleType::class, 'latest_cv'],
    'hasOne with new' => [ComplexTypeHandlersWithNullableHasOneWhenLoaded_SampleType::class, 'latest_cv_new'],
    'latestOfMany with make' => [ComplexTypeHandlersWithNullableHasOneWhenLoaded_SampleType::class, 'latest_cv_of_many'],
    'latestOfMany with new' => [ComplexTypeHandlersWithNullableHasOneWhenLoaded_SampleType::class, 'latest_cv_of_many_new'],
]);

it('gets json resource type with when counted', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [
        JsonResourceTypeToSchema::class,
        AnonymousResourceCollectionTypeToSchema::class,
    ]);
    $extension = new JsonResourceTypeToSchema($infer, $transformer, $this->context->openApi->components, $this->context);

    $type = new ObjectType(ComplexTypeHandlersWithWhenCounted_SampleType::class);

    assertMatchesSnapshot($extension->toSchema($type)->resolve()->toArray());
});

it('getOrCreateSchemaReference creates schema on first call', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    $reference = ClassBasedReference::create('schemas', GetOrCreateSchemaReferenceTest_SampleType::class, $this->context->openApi->components);

    $factoryCalls = 0;
    $result = $transformer->getOrCreateSchemaReference($reference, function () use (&$factoryCalls) {
        $factoryCalls++;

        return (new OpenApiObjectType)
            ->addProperty('id', new OpenApiIntegerType)
            ->setRequired(['id']);
    });

    expect($factoryCalls)->toBe(1)
        ->and($result->toArray())->toBe([
            '$ref' => '#/components/schemas/GetOrCreateSchemaReferenceTest_SampleType',
        ])
        ->and($this->context->openApi->components->getSchema(GetOrCreateSchemaReferenceTest_SampleType::class)->toArray())->toBe([
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
            ],
            'required' => ['id'],
        ]);
});

it('getOrCreateSchemaReference reuses existing reference without calling factory again', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    $reference = ClassBasedReference::create('schemas', GetOrCreateSchemaReferenceTest_SampleType::class, $this->context->openApi->components);

    $factoryCalls = 0;
    $schemaFactory = function () use (&$factoryCalls) {
        $factoryCalls++;

        return (new OpenApiObjectType)
            ->addProperty('id', new OpenApiIntegerType)
            ->setRequired(['id']);
    };

    $transformer->getOrCreateSchemaReference($reference, $schemaFactory);

    $secondReference = ClassBasedReference::create('schemas', GetOrCreateSchemaReferenceTest_SampleType::class, $this->context->openApi->components);
    $result = $transformer->getOrCreateSchemaReference($secondReference, function () use (&$factoryCalls) {
        $factoryCalls++;

        return (new OpenApiObjectType)
            ->addProperty('name', new OpenApiStringType)
            ->setRequired(['name']);
    });

    expect($factoryCalls)->toBe(1)
        ->and($result->toArray())->toBe([
            '$ref' => '#/components/schemas/GetOrCreateSchemaReferenceTest_SampleType',
        ])
        ->and($this->context->openApi->components->getSchema(GetOrCreateSchemaReferenceTest_SampleType::class)->toArray()['properties'])
        ->toHaveKey('id')
        ->not->toHaveKey('name');
});

it('getOrCreateSchemaReference removes schema when factory returns null', function () {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);

    $reference = ClassBasedReference::create('schemas', GetOrCreateSchemaReferenceTest_EmptyType::class, $this->context->openApi->components);

    $result = $transformer->getOrCreateSchemaReference($reference, fn () => null);

    expect($result->toArray())->toBe([
        '$ref' => '#/components/schemas/GetOrCreateSchemaReferenceTest_EmptyType',
    ])
        ->and($this->context->openApi->components->hasSchema(GetOrCreateSchemaReferenceTest_EmptyType::class))->toBeFalse();
});

it('gets json resource type reference', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ComplexTypeHandlersTest_SampleType::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ComplexTypeHandlersTest_SampleType',
    ]);

    assertMatchesSnapshot($this->context->openApi->components->getSchema(ComplexTypeHandlersTest_SampleType::class)->toArray());
});

it('gets nullable type reference', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new Union([
        new ObjectType(ComplexTypeHandlersTest_SampleType::class),
        new NullType,
    ]);

    expect($transformer->transform($type)->toArray())->toBe([
        'anyOf' => [
            ['$ref' => '#/components/schemas/ComplexTypeHandlersTest_SampleType'],
            ['type' => 'null'],
        ],
    ]);
});

it('infers date column when casted to date', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [\Dedoc\Scramble\Support\TypeToSchemaExtensions\ModelToSchema::class]);

    $transformer->transform(new ObjectType(SamplePostWithDateApprovedAtModel::class));

    expect($this->context->openApi->components->getSchema(SamplePostWithDateApprovedAtModel::class)->toArray()['properties']['approved_at'])->toBe([
        'type' => ['string', 'null'],
        'format' => 'date',
    ]);
});

it('preserves cast date formats through compatible model property annotations', function () {
    $transformer = new TypeTransformer(app(Infer::class), $this->context, [CarbonInterfaceToSchema::class, JsonResourceTypeToSchema::class]);

    $transformer->transform(new ObjectType(InferTypesTest_JsonResourceWithAnnotatedCarbonAttributes::class));

    $properties = $this->context->openApi->components->getSchema(InferTypesTest_JsonResourceWithAnnotatedCarbonAttributes::class)->toArray()['properties'];

    expect($properties['date'])->toBe([
        'type' => 'string',
        'format' => 'date',
    ])->and($properties['nullable_date'])->toBe([
        'type' => ['string', 'null'],
        'format' => 'date',
    ]);
});

/**
 * @property \Carbon\Carbon $body
 * @property \Carbon\Carbon|null $title
 */
class SamplePostWithDateApprovedAtModel extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'posts';

    protected $casts = [
        'body' => 'datetime:Y-m-d',
        'title' => 'datetime:Y-m-d',
        'approved_at' => 'datetime:Y-m-d',
    ];
}

/**
 * @property SamplePostWithDateApprovedAtModel $resource
 */
class InferTypesTest_JsonResourceWithAnnotatedCarbonAttributes extends JsonResource
{
    public function toArray($request)
    {
        return [
            'date' => $this->resource->body,
            'nullable_date' => $this->resource->title,
        ];
    }
}

it('infers date column directly referenced in json as date-time', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [CarbonInterfaceToSchema::class, JsonResourceTypeToSchema::class]);

    $type = new ObjectType(InferTypesTest_JsonResourceWithCarbonAttribute::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/InferTypesTest_JsonResourceWithCarbonAttribute',
    ]);

    $schema = $this->context->openApi->components->getSchema(InferTypesTest_JsonResourceWithCarbonAttribute::class)->toArray();

    expect($schema['properties']['created_at'])->toBe([
        'type' => ['string', 'null'],
        'format' => 'date-time',
    ]);

    expect($schema['properties']['deleted_at'])->toBe([
        'type' => 'string',
        'format' => 'date-time',
    ]);

    expect($schema['required'])->toBe([
        'id',
        'created_at',
        'updated_at',
    ]);
});

it('supports @example tag in api resource', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithExamples::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithExamples',
    ]);

    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithExamples::class)->toArray()['properties']['id'])->toBe([
        'type' => 'integer',
        'examples' => [
            'Foo',
            'Multiword example',
        ],
    ]);
});

it('supports @format tag in api resource', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithFormat::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithFormat',
    ]);

    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithFormat::class)->toArray()['properties']['now'])->toBe([
        'type' => 'string',
        'format' => 'date-time',
    ]);
});

it('supports @deprecated tag in api resource', function () {
    $transformer = new TypeTransformer(app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithDeprecated::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithDeprecated',
    ]);

    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithDeprecated::class)->toArray()['properties']['old_field'])->toBe([
        'type' => 'integer',
        'deprecated' => true,
    ]);

    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithDeprecated::class)->toArray()['properties']['old_field_with_description'])->toBe([
        'type' => 'string',
        'description' => 'Use new_field instead.',
        'deprecated' => true,
    ]);
});

it('excludes properties with @hidden annotation from api resource schema', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithHidden::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithHidden',
    ]);

    $properties = $this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithHidden::class)->toArray()['properties'];
    expect($properties)->toHaveKey('visible')
        ->and($properties)->not->toHaveKey('secret');
});

it('supports simple comments descriptions in api resource', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [CarbonInterfaceToSchema::class, JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithSimpleDescription::class);

    expect($transformer->transform($type)->toArray())->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithSimpleDescription',
    ]);

    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithSimpleDescription::class)->toArray()['properties']['now'])->toBe([
        'type' => 'string',
        'format' => 'date-time',
        'description' => 'The date of the current moment.',
    ]);
    expect($this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithSimpleDescription::class)->toArray()['properties']['now2'])->toBe([
        'type' => 'string',
        'format' => 'date-time',
        'description' => 'Inline comments are also supported.',
    ]);
});

it('supports list types', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithList::class);

    $schema = $transformer->transform($type)->toArray();
    $component = $this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithList::class)->toArray();

    expect($schema)->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithList',
    ]);

    expect($component)
        ->toBe([
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'integer',
                    ],
                ],
            ],
            'required' => ['items'],
        ]);
});

it('supports integers', function () {
    $transformer = new TypeTransformer(app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $type = new ObjectType(ApiResourceTest_ResourceWithIntegers::class);

    $schema = $transformer->transform($type)->toArray();
    $component = $this->context->openApi->components->getSchema(ApiResourceTest_ResourceWithIntegers::class)->toArray();

    expect($schema)->toBe([
        '$ref' => '#/components/schemas/ApiResourceTest_ResourceWithIntegers',
    ]);

    expect($component)
        ->toBe([
            'type' => 'object',
            'properties' => [
                'zero' => [
                    'type' => 'integer',
                ],
                'one' => [
                    'type' => 'integer',
                    'minimum' => 1,
                ],
                'minus_one' => [
                    'type' => 'integer',
                    'maximum' => -1,
                ],
                'minus_two' => [
                    'type' => 'integer',
                    'maximum' => 0,
                ],
                'two' => [
                    'type' => 'integer',
                    'minimum' => 0,
                ],
                'three' => [
                    'type' => 'integer',
                ],
                'four' => [
                    'type' => 'integer',
                    'minimum' => 4,
                    'maximum' => 5,
                ],
                'four_max' => [
                    'type' => 'integer',
                    'minimum' => 4,
                ],
                'min_to_five' => [
                    'type' => 'integer',
                    'maximum' => 5,
                ],
                'max_to_five' => [
                    'type' => 'integer',
                ],
                'five_to_min' => [
                    'type' => 'integer',
                ],
            ],
            'required' => [
                'zero',
                'one',
                'minus_one',
                'minus_two',
                'two',
                'three',
                'four',
                'four_max',
                'min_to_five',
                'max_to_five',
                'five_to_min',
            ],
        ]);
});

class GetOrCreateSchemaReferenceTest_SampleType {}

class GetOrCreateSchemaReferenceTest_EmptyType {}

class ComplexTypeHandlersTest_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'foo' => 1,
            $this->mergeWhen(true, [
                'hey' => 'ho',
            ]),
            $this->merge([
                'bar' => 'foo',
            ]),
        ];
    }
}

class ComplexTypeHandlersWithNestedTest_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'foo' => 1,
            'wait' => [
                'one' => 1,
                $this->merge([
                    'bar' => 'foo',
                    'kek' => [
                        $this->merge([
                            'bar' => 'foo',
                        ]),
                    ],
                ]),
            ],
            $this->mergeWhen(true, [
                'hey' => 'ho',
            ]),
            $this->merge([
                'bar' => 'foo',
            ]),
        ];
    }
}

class ComplexTypeHandlersWithWhen_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'foo' => $this->when(true, fn () => 1),
            'bar' => $this->when(true, fn () => 'b', null),
        ];
    }
}

/**
 * @property ComplexTypeHandlersWithAnnotatedWhen_Dto $resource
 */
class ComplexTypeHandlersWithAnnotatedWhen_SampleType extends JsonResource
{
    public function toArray($request)
    {
        /** @var array{prop_1: int, prop_2?: bool} $props */
        $props = $this->resource->props;

        return [
            /** @var int */
            'required_prop' => $props['prop_1'],
            /** @var bool */
            'conditional_prop' => $this->when(
                array_key_exists('prop_2', $props),
                fn () => $props['prop_2'],
            ),
        ];
    }
}

class ComplexTypeHandlersWithAnnotatedWhen_Dto
{
    /** @var array<string, mixed> */
    public array $props;
}

class ComplexTypeHandlersWithWhenLoaded_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'opt_foo_new' => new ComplexTypeHandlersWithWhen_SampleType($this->whenLoaded('foo')),
            'opt_foo_make' => ComplexTypeHandlersWithWhen_SampleType::make($this->whenLoaded('foo')),
            'opt_foo_collection' => ComplexTypeHandlersWithWhen_SampleType::collection($this->whenLoaded('foo')),
            'foo_new' => new ComplexTypeHandlersWithWhen_SampleType($this->foo),
            'foo_make' => ComplexTypeHandlersWithWhen_SampleType::make($this->foo),
            'foo_collection' => ComplexTypeHandlersWithWhen_SampleType::collection($this->foo),
            'bar' => $this->whenLoaded('bar', fn () => 1),
            'bar_nullable' => $this->whenLoaded('bar', fn () => 's', null),
        ];
    }
}

/**
 * @property ComplexTypeHandlersWithNullableRelationModel $resource
 */
class ComplexTypeHandlersWithNullableWhenLoaded_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'submitted_by' => ComplexTypeHandlersWithWhen_SampleType::make($this->whenLoaded('submittedBy')),
            'submitted_by_new' => new ComplexTypeHandlersWithWhen_SampleType($this->whenLoaded('submittedBy')),
        ];
    }
}

/**
 * @property ComplexTypeHandlersWithSubmitterModel $resource
 */
class ComplexTypeHandlersWithNullableHasOneWhenLoaded_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'latest_cv' => ComplexTypeHandlersWithWhen_SampleType::make($this->whenLoaded('latestCv')),
            'latest_cv_new' => new ComplexTypeHandlersWithWhen_SampleType($this->whenLoaded('latestCv')),
            'latest_cv_of_many' => ComplexTypeHandlersWithWhen_SampleType::make($this->whenLoaded('latestCvOfMany')),
            'latest_cv_of_many_new' => new ComplexTypeHandlersWithWhen_SampleType($this->whenLoaded('latestCvOfMany')),
        ];
    }
}

class ComplexTypeHandlersWithNullableRelationModel extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'relation_nullability_models';

    public function submittedBy()
    {
        return $this->belongsTo(ComplexTypeHandlersWithSubmitterModel::class, 'nullable_owner_id');
    }
}

class ComplexTypeHandlersWithSubmitterModel extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'relation_nullability_owners';

    public function latestCv()
    {
        return $this->hasOne(ComplexTypeHandlersWithNullableRelationModel::class, 'required_owner_id');
    }

    public function latestCvOfMany()
    {
        return $this->hasOne(ComplexTypeHandlersWithNullableRelationModel::class, 'required_owner_id')->latestOfMany();
    }
}

class ComplexTypeHandlersWithWhenCounted_SampleType extends JsonResource
{
    public function toArray($request)
    {
        return [
            'bar_single' => $this->whenCounted('bar'),
            'bar_fake_count' => $this->whenCounted('bar', 1),
            'bar_different_literal_types' => $this->whenCounted('bar', fn () => 1, 5),
            'bar_identical_literal_types' => $this->whenCounted('bar', fn () => 1, 1),
            'bar_string' => $this->whenCounted('bar', fn () => '2'),
            'bar_int' => $this->whenCounted('bar', fn () => 1),
            'bar_useless' => $this->whenCounted('bar', null),
            'bar_nullable' => $this->whenCounted('bar', fn () => 3, null),
        ];
    }
}

/**
 * @property SamplePostModel $resource
 */
class InferTypesTest_JsonResourceWithCarbonAttribute extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->whenNotNull($this->deleted_at),
        ];
    }
}

/**
 * @property SamplePostModel $resource
 */
class ApiResourceTest_ResourceWithExamples extends JsonResource
{
    public function toArray($request)
    {
        return [
            /**
             * @example Foo
             * @example Multiword example
             */
            'id' => $this->id,
        ];
    }
}

class ApiResourceTest_ResourceWithList extends JsonResource
{
    public function toArray($request)
    {
        return [
            /** @var list<int> $items */
            'items' => $this->resource->items,
        ];
    }
}

/**
 * @property SamplePostModel $resource
 */
class ApiResourceTest_ResourceWithFormat extends JsonResource
{
    public function toArray($request)
    {
        return [
            /**
             * @var string $now
             *
             * @format date-time
             */
            'now' => now(),
        ];
    }
}

/**
 * @property SamplePostModel $resource
 */
class ApiResourceTest_ResourceWithDeprecated extends JsonResource
{
    public function toArray($request)
    {
        return [
            /**
             * @deprecated
             */
            'old_field' => $this->id,
            /**
             * @deprecated Use new_field instead.
             */
            'old_field_with_description' => $this->title,
        ];
    }
}

/**
 * @property SamplePostModel $resource
 */
class ApiResourceTest_ResourceWithHidden extends JsonResource
{
    public function toArray($request)
    {
        return [
            'visible' => $this->id,
            /**
             * @hidden
             */
            'secret' => $this->title,
        ];
    }
}

class ApiResourceTest_ResourceWithSimpleDescription extends JsonResource
{
    public function toArray($request)
    {
        return [
            /**
             * The date of the current moment.
             */
            'now' => now(),
            // Inline comments are also supported.
            'now2' => now(),
        ];
    }
}

class ApiResourceTest_ResourceWithIntegers extends JsonResource
{
    public function toArray($request)
    {
        return [
            /** @var int */
            'zero' => 0,
            /** @var positive-int */
            'one' => 1,
            /** @var negative-int */
            'minus_one' => -1,
            /** @var non-positive-int */
            'minus_two' => -2,
            /** @var non-negative-int */
            'two' => 2,
            /** @var non-zero-int */
            'three' => 3,
            /** @var int<4, 5> */
            'four' => 4,
            /** @var int<4, max> */
            'four_max' => 4,
            /** @var int<min, 5> */
            'min_to_five' => 4,
            /** @var int<max, 5> */
            'max_to_five' => 4,
            /** @var int<5, min> */
            'five_to_min' => 4,
        ];
    }
}

enum StatusTwo: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case ARCHIVED = 'archived';
}

enum StatusThree: string
{
    /**
     * Drafts are the posts that are not visible by visitors.
     */
    case DRAFT = 'draft';
    /**
     * Published posts are visible to visitors.
     */
    case PUBLISHED = 'published';
    /**
     * Archived posts are not visible to visitors.
     */
    case ARCHIVED = 'archived';
}

/**
 * Description for StatusFour.
 */
enum StatusFour: string
{
    /**
     * Drafts are the posts that are not visible by visitors.
     */
    case DRAFT = 'draft';
}

enum InvalidEnumValues: string
{
    case PLUS = '+';
    case MINUS = '-';
    case ONE = '1';
}

class NullableConcatenatedName_Resource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'name' => $this->getName($this->resource),
        ];
    }

    private function getName($model)
    {
        if ($model instanceof NullableConcatenatedName_Named) {
            return $model->name;
        }

        if ($model instanceof NullableConcatenatedName_Pair) {
            return $model->left->name.' / '.$model->right->name;
        }

        return null;
    }
}

class NullableConcatenatedName_Named
{
    public string $name;
}

class NullableConcatenatedName_Pair
{
    public NullableConcatenatedName_Named $left;

    public NullableConcatenatedName_Named $right;
}

it('documents a mapped relation collection after a method call on it', function () {
    $transformer = new TypeTransformer($infer = app(Infer::class), $this->context, [JsonResourceTypeToSchema::class]);

    $transformer->transform(new ObjectType(MappedRelationAfterCall_Resource::class));

    expect($this->context->openApi->components->getSchema(MappedRelationAfterCall_Resource::class)->toArray()['properties']['children'])->toBe([
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
            ],
            'required' => ['id'],
        ],
    ]);
});

class MappedRelationAfterCall_Resource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'children' => $this->children($this->resource),
        ];
    }

    private function children(SamplePostModel $post): array
    {
        $children = $post->children;
        $children->count();

        return $children->map(fn (SamplePostModel $child): array => ['id' => $child->id])->all();
    }
}

it('documents unpacked mapped attribute-scoped queries as an array of objects', function () {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);
    $type = getStatementType('(new '.UnpackedCollections_TypeToSchemaTransformerTest::class.')->scopedRewards()');

    expect($transformer->transform($type)->toArray())->toBe([
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer']],
            'required' => ['id'],
        ],
    ]);
})->skip(fn () => ! class_exists(Scope::class));

class UnpackedCollections_TypeToSchemaTransformerTest
{
    public function scopedRewards(): array
    {
        $first = UnpackedScopedModel_TypeToSchemaTransformerTest::query()
            ->available()
            ->get()
            ->map(fn (UnpackedScopedModel_TypeToSchemaTransformerTest $post): array => ['id' => $post->id]);
        $second = UnpackedScopedModel_TypeToSchemaTransformerTest::query()
            ->available()
            ->get()
            ->map(fn (UnpackedScopedModel_TypeToSchemaTransformerTest $post): array => ['id' => $post->id]);

        return [...$first->values()->all(), ...$second->values()->all()];
    }
}

class UnpackedScopedModel_TypeToSchemaTransformerTest extends SamplePostModel
{
    #[Scope]
    protected function available(Builder $query): Builder
    {
        return $query->where('approved', true);
    }
}

it('preserves non-empty constraints for PHPDoc string, array, and list types', function (string $doc, array $expected) {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);
    $varNode = PhpDoc::parse($doc)->getVarTagValues()[0];
    $type = PhpDocTypeHelper::toType($varNode->type);

    expect($transformer->transform($type)->toArray())->toBe($expected);
})->with([
    'non-empty-string' => ['/** @var non-empty-string */', ['type' => 'string', 'minLength' => 1]],
    'non-falsy-string' => ['/** @var non-falsy-string */', ['type' => 'string', 'minLength' => 1]],
    'truthy-string' => ['/** @var truthy-string */', ['type' => 'string', 'minLength' => 1]],
    'non-empty-lowercase-string' => ['/** @var non-empty-lowercase-string */', ['type' => 'string', 'minLength' => 1]],
    'non-empty-uppercase-string' => ['/** @var non-empty-uppercase-string */', ['type' => 'string', 'minLength' => 1]],
    'non-empty-literal-string' => ['/** @var non-empty-literal-string */', ['type' => 'string', 'minLength' => 1]],
    'nullable non-empty-string' => ['/** @var ?non-empty-string */', ['type' => ['string', 'null'], 'minLength' => 1]],
    'non-empty-array<int>' => ['/** @var non-empty-array<int> */', ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]],
    'non-empty-array<int, string>' => ['/** @var non-empty-array<int, string> */', ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]],
    'non-empty-list<int>' => ['/** @var non-empty-list<int> */', ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]],
    'nullable non-empty-list<int>' => ['/** @var ?non-empty-list<int> */', ['type' => ['array', 'null'], 'items' => ['type' => 'integer'], 'minItems' => 1]],
    'non-empty-array<string, int>' => ['/** @var non-empty-array<string, int> */', ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1]],
    'nullable non-empty-array<string, int>' => ['/** @var ?non-empty-array<string, int> */', ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1]],
    'non-empty-array<array-key, int>' => ['/** @var non-empty-array<array-key, int> */', ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1]],
    'nested non-empty-array<string, non-empty-string>' => [
        '/** @var non-empty-array<string, non-empty-string> */',
        ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'minLength' => 1], 'minProperties' => 1],
    ],
    'union non-empty-string|int' => [
        '/** @var non-empty-string|int */',
        ['anyOf' => [['type' => 'string', 'minLength' => 1], ['type' => 'integer']]],
    ],
    'union non-empty-array<int>|string' => [
        '/** @var non-empty-array<int>|string */',
        ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1], ['type' => 'string']]],
    ],
    'union non-empty-array<string, int>|int' => [
        '/** @var non-empty-array<string, int>|int */',
        ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1], ['type' => 'integer']]],
    ],
]);

it('preserves minItems for bare non-empty-array and non-empty-list PHPDoc types', function (string $doc) {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);
    $varNode = PhpDoc::parse($doc)->getVarTagValues()[0];
    $type = PhpDocTypeHelper::toType($varNode->type);

    expect(json_encode($transformer->transform($type)->toArray()))
        ->toBe('{"type":"array","items":{},"minItems":1}');
})->with([
    'bare non-empty-array' => ['/** @var non-empty-array */'],
    'bare non-empty-list' => ['/** @var non-empty-list */'],
]);

it('serializes non-empty constraints in OpenAPI 3.2', function (string $doc, array $expected) {
    $transformer = app(TypeTransformer::class, ['context' => $this->context]);
    $varNode = PhpDoc::parse($doc)->getVarTagValues()[0];
    $type = PhpDocTypeHelper::toType($varNode->type);

    expect($transformer->transform($type)->serializeAs32())->toBe($expected);
})->with([
    'non-empty-string' => ['/** @var non-empty-string */', ['type' => 'string', 'minLength' => 1]],
    'non-empty-list<int>' => ['/** @var non-empty-list<int> */', ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]],
    'non-empty-array<string, int>' => ['/** @var non-empty-array<string, int> */', ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1]],
    'nullable non-empty-array<string, int>' => ['/** @var ?non-empty-array<string, int> */', ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1]],
]);

it('documents plain object properties with non-empty PHPDoc constraints', function () {
    $transformer = new TypeTransformer(app(Infer::class), $this->context, [
        PlainObjectToSchema::class,
    ]);

    $transformer->transform(new ObjectType(NonEmptyProperties_TypeToSchemaTransformerTest::class));
    $component = $this->context->openApi->components
        ->getSchema(NonEmptyProperties_TypeToSchemaTransformerTest::class)
        ->toArray();

    expect($component)->toBe([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'minLength' => 1],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1],
            'values' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1],
            'map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'minProperties' => 1],
        ],
        'required' => ['name', 'ids', 'values', 'map'],
    ]);
});

class NonEmptyProperties_TypeToSchemaTransformerTest
{
    /** @var non-empty-string */
    public string $name;

    /** @var non-empty-list<int> */
    public array $ids;

    /** @var non-empty-array<int> */
    public array $values;

    /** @var non-empty-array<string, int> */
    public array $map;
}
