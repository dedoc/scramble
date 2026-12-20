<?php

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecuritySchemes\ApiKeySecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\DeepParametersMerger;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\RulesToParameters;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

beforeEach(function () {
    $this->openApiTransformer = $openApiTransformer = app()->make(TypeTransformer::class, [
        'context' => new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig),
    ]);
    $this->buildRulesToParameters = function (array $rules) use ($openApiTransformer): RulesToParameters {
        return new RulesToParameters($rules, [], $openApiTransformer);
    };
});

function validationRulesToDocumentationWithDeep($rulesToParameters)
{
    return (new DeepParametersMerger(collect($rulesToParameters->handle())))
        ->handle();
}

// @todo: move rules from here to Generator/Request/ValidationRulesDocumentation test
it('maintains parameter order when merging nested rules', function () {
    $rules = [
        'name' => 'string|required',
        'status' => 'array|required',
        'status.*' => 'string',
        'type' => 'string|nullable',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect(collect($params)->pluck('name')->all())->toBe(['name', 'status', 'type']);
});

it('supports present rule', function () {
    $rules = [
        'password' => ['present'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'password',
            'in' => 'query',
            'required' => true,
            'schema' => ['type' => 'string'],
        ]);
});

it('supports present rule on array', function () {
    $rules = [
        'users' => ['present', 'array'],
        'users.*' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'users',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'required' => true,
        ]);
});

it('sets minItems 1 when required rule is used on array', function () {
    $rules = [
        'items' => 'required|array',
        'items.*' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'items',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'minItems' => 1,
            ],
            'required' => true,
        ]);
});

it('does not override explicit minItems when required rule is used on array', function () {
    $rules = [
        'items' => 'required|array|min:3',
        'items.*' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'items',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'minItems' => 3,
            ],
            'required' => true,
        ]);
});

it('sets minLength 1 when required rule is used on string', function (array $rules, array $schema) {
    $params = ($this->buildRulesToParameters)(['name' => $rules])->handle();

    expect($params[0]->schema->toArray())->toBe($schema);
})->with([
    'required before string' => [['required', 'string'], ['type' => 'string', 'minLength' => 1]],
    'required after string' => [['string', 'required'], ['type' => 'string', 'minLength' => 1]],
    'nullable string' => [['nullable', 'required', 'string'], ['type' => ['string', 'null'], 'minLength' => 1]],
]);

it('does not override explicit minLength when required rule is used on string', function (array $rules, float $min) {
    $params = ($this->buildRulesToParameters)(['name' => $rules])->handle();

    expect($params[0]->schema->toArray())->toBe(['type' => 'string', 'minLength' => $min]);
})->with([
    'positive min' => [['required', 'string', 'min:3'], 3.0],
    'zero min' => [['required', 'string', 'min:0'], 0.0],
]);

it('does not add minLength to optional strings or strings constrained by enum or format', function (array $rules) {
    $params = ($this->buildRulesToParameters)(['name' => $rules])->handle();

    expect($params[0]->schema->toArray())->not->toHaveKey('minLength');
})->with([
    'optional string' => [['string']],
    'nullable string' => [['nullable', 'string']],
    'required without string rule' => [['required']],
    'required string with in rule' => [['required', 'string', 'in:a,b']],
    'required string with email format' => [['required', 'string', 'email']],
    'required string with uuid format' => [['required', 'string', 'uuid']],
    'required string with date format' => [['required', 'string', 'date']],
    'required file' => [['required', 'file']],
    'required image' => [['required', 'image']],
]);

it('does not add minLength to required enum and in rule objects', function () {
    $params = ($this->buildRulesToParameters)([
        'status' => ['required', Rule::enum(StatusValidationEnum::class)],
        'choice' => ['required', 'string', Rule::in(['a', 'b'])],
    ])->handle();

    expect($params[0]->schema->toArray())->not->toHaveKey('minLength')
        ->and($params[1]->schema->toArray())->not->toHaveKey('minLength');
});

it('converts distinct rule into "uniqueItems" on the containing array', function () {
    $rules = [
        'items' => ['required', 'array'],
        'items.*' => ['integer', 'distinct'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'items',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
                'minItems' => 1,
                'uniqueItems' => true,
            ],
            'required' => true,
        ]);
});

it('converts distinct rule into "uniqueItems" when the containing array has no rules on its own', function () {
    $rules = [
        'items.*' => ['integer', 'distinct'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'items',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
                'uniqueItems' => true,
            ],
        ]);
});

it('converts distinct rule on array items property into "uniqueItems" on the containing array', function () {
    $rules = [
        'items' => ['array'],
        'items.*.id' => ['integer', 'distinct:strict'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'items',
            'schema' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer'],
                    ],
                ],
                'uniqueItems' => true,
            ],
        ]);
});

it('converts distinct rule into "uniqueItems" on the closest containing array', function () {
    $rules = [
        'groups' => ['array'],
        'groups.*.items' => ['array'],
        'groups.*.items.*' => ['string', 'distinct:ignore_case'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'groups',
            'schema' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'uniqueItems' => true,
                        ],
                    ],
                ],
            ],
        ])
        ->and($params[0]['schema'])
        ->not->toHaveKey('uniqueItems');
});

it('ignores distinct rule when it is not applied to array items', function () {
    $rules = [
        'name' => ['string', 'distinct'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'name',
            'schema' => ['type' => 'string'],
        ]);
});

it('supports present rule in array', function () {
    $rules = [
        'user.password' => ['present'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'user',
            'in' => 'query',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'password' => ['type' => 'string'],
                ],
                'required' => ['password'],
            ],
        ]);
});

it('supports confirmed rule', function () {
    $rules = [
        'password' => ['required', 'min:8', 'confirmed'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(2)
        ->and($params[1])
        ->toMatchArray(['name' => 'password_confirmation']);
});

it('supports confirmed rule with custom confirmation field', function () {
    $rules = [
        'password' => ['required', 'min:8', 'confirmed:password_repeat'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(2)
        ->and($params[1])
        ->toMatchArray(['name' => 'password_repeat']);
});

it('supports Rule::when', function () {
    $rules = [
        'password' => [Rule::when(0, ['boolean'])],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'schema' => [
                'type' => 'boolean',
            ],
        ]);
});

it('supports Rule::when with one required case', function () {
    $rules = [
        'foo' => Rule::when(0, ['boolean', 'required']),
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'foo',
            'in' => 'query',
            'schema' => [
                'type' => 'boolean',
            ],
        ]);
});

it('supports Rule::when with all cases', function () {
    $rules = [
        'foo' => [
            'required',
            'string',
            Rule::when(0, ['min:1'], ['min:3']),
            Rule::when(0, ['max:4'], ['max:15']),
        ],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'name' => 'foo',
            'in' => 'query',
            'required' => true,
            'schema' => [
                'anyOf' => [
                    [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 4,
                    ],
                    [
                        'type' => 'string',
                        'minLength' => 3,
                        'maxLength' => 4,
                    ],
                    [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 15,
                    ],
                    [
                        'type' => 'string',
                        'minLength' => 3,
                        'maxLength' => 15,
                    ],
                ],
            ],
        ]);
});

it('supports confirmed rule in array', function () {
    $rules = [
        'user.password' => ['required', 'min:8', 'confirmed'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'password' => ['type' => 'string', 'minLength' => 8],
                    'password_confirmation' => ['type' => 'string', 'minLength' => 8],
                ],
                'required' => ['password', 'password_confirmation'],
            ],
        ]);
});

it('supports confirmed rule in array with custom field', function () {
    $rules = [
        'user.password' => ['required', 'min:8', 'confirmed:user.password_repeat'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'password' => ['type' => 'string', 'minLength' => 8],
                    'password_repeat' => ['type' => 'string', 'minLength' => 8],
                ],
                'required' => ['password', 'password_repeat'],
            ],
        ]);
});

it('supports sometimes rule before required', function () {
    $rules = [
        'user.param1' => ['sometimes', 'required', 'min:8'],
        'user.param2' => ['required', 'min:8'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'param1' => ['type' => 'string', 'minLength' => 8],
                    'param2' => ['type' => 'string', 'minLength' => 8],
                ],
                'required' => ['param2'],
            ],
        ]);
});

it('properly handles nested required rules for object by making object required', function () {
    $rules = [
        'foo.param1' => ['required', 'integer'],
        'foo.param2' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toMatchArray([
            'required' => true,
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'param1' => ['type' => 'integer'],
                    'param2' => ['type' => 'string'],
                ],
                'required' => ['param1'],
            ],
        ]);
});

it('properly handles nested required rules for array by not making array required', function () {
    $rules = [
        'items.*.param1' => ['required', 'integer'],
        'items.*.param2' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toBe([
            'name' => 'items',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'param1' => [
                            'type' => 'integer',
                        ],
                        'param2' => [
                            'type' => 'string',
                        ],
                    ],
                    'required' => [
                        'param1',
                    ],
                ],
            ],
        ]);
});

it('properly handles nested required rules for array item object by not making array required but marking object required', function () {
    $rules = [
        'items.*.item.param1' => ['required', 'integer'],
        'items.*.item.param2' => ['string'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(1)
        ->and($params[0])
        ->toBe([
            'name' => 'items',
            'in' => 'query',
            'schema' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'item' => [
                            'type' => 'object',
                            'properties' => [
                                'param1' => ['type' => 'integer'],
                                'param2' => ['type' => 'string'],
                            ],
                            'required' => ['param1'],
                        ],
                        'required' => ['item'],
                    ],
                ],
            ],
        ]);
})->todo('known issue, should be fixed');

it('supports multiple confirmed rule', function () {
    $rules = [
        'password' => ['required', 'min:8', 'confirmed'],
        'email' => ['required', 'email', 'confirmed'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->map->toArray()->all())
        ->toHaveCount(4)
        ->and($params[2])
        ->toMatchArray(['name' => 'password_confirmation'])
        ->and($params[3])
        ->toMatchArray(['name' => 'email_confirmation']);
});

it('works when last validation item is items array', function () {
    $rules = [
        'items.*.name' => 'required|string',
        'items.*.email' => 'email',
        'items.*' => 'array',
        'items' => ['array', 'min:1', 'max:10'],
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params = collect($params)->map->toArray()->all())
        ->toBe([
            [
                'name' => 'items',
                'in' => 'query',
                'schema' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => [
                                'type' => 'string',
                                'minLength' => 1,
                            ],
                            'email' => [
                                'type' => 'string',
                                'format' => 'email',
                            ],
                        ],
                        'required' => [
                            0 => 'name',
                        ],
                    ],
                    'minItems' => 1.0,
                    'maxItems' => 10.0,
                ],
            ],
        ]);
});

it('extract rules from array like rules', function () {
    $rules = [
        'id' => 'int',
        'some' => 'required|array',
        'some.*.id' => 'required|int',
        'some.*.name' => 'string',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('extract rules from array rules', function () {
    $rules = [
        'foo' => 'array',
        'foo.id' => 'int',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('extract rules from array rules with both wildcard and specific props', function () {
    $rules = [
        'foo' => 'array:a,b,c,d',
        'foo.*' => 'int',
        'foo.a' => 'boolean',
        'foo.b' => 'array:x,y,z',
        'other' => 'int',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    $fooParams = collect($params)->keyBy('name')->get('foo');
    $fooProperties = $fooParams->schema->toArray()['properties'];

    $otherParams = collect($params)->keyBy('name')->get('other');

    expect($fooProperties)->toHaveCount(4)
        ->and($fooProperties['a']['type'])->toBe('boolean')
        ->and($fooProperties['b']['type'])->toBe('object')
        ->and($fooProperties['c']['type'])->toBe('integer')
        ->and($fooProperties['d']['type'])->toBe('integer')
        ->and($otherParams->schema->toArray()['type'])->toBe('integer');
});

it('supports array rule details', function () {
    $rules = [
        'destination' => 'array:lat,lon|required',
        'destination.lat' => 'numeric|required|min:54|max:60',
        'destination.lon' => 'numeric|required|min:20|max:28.5',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(json_encode(collect($params)->map->toArray()->all()));
});

it('supports array rule params', function () {
    $rules = [
        'destination' => 'array:lat,lon|required',
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('does not require the keys allowed by array rule', function () {
    $rules = [
        'appearance' => 'sometimes|array:theme,font,style',
        'appearance.theme' => 'sometimes|string',
        'appearance.font' => 'required|string',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    $appearance = collect($params)->keyBy('name')->get('appearance')->schema->toArray();

    expect($appearance['properties'])->toHaveKeys(['theme', 'font', 'style'])
        ->and($appearance['required'])->toBe(['font']);
});

it('extract rules from enum rule', function () {
    $rules = [
        'status' => new Enum(StatusValidationEnum::class),
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

if (method_exists(Enum::class, 'only')) {
    it('extract rules from enum rule with only', function () {
        $rules = [
            'status' => (new Enum(StatusValidationEnum::class))->only([StatusValidationEnum::DRAFT, StatusValidationEnum::ARCHIVED]),
        ];

        $params = ($this->buildRulesToParameters)($rules)->handle();

        expect($params[0]->toArray()['schema'])->toBe([
            'type' => 'string',
            'enum' => [
                'draft',
                'archived',
            ],
        ]);
    });

    it('extract rules from enum rule with except', function () {
        $rules = [
            'status' => (new Enum(StatusValidationEnum::class))->except(StatusValidationEnum::DRAFT),
        ];

        $params = ($this->buildRulesToParameters)($rules)->handle();

        expect($params[0]->toArray()['schema'])->toBe([
            'type' => 'string',
            'enum' => [
                'published',
                'archived',
            ],
        ]);
    });
}

it('extract rules from object like rules', function () {
    $rules = [
        'channels.agency' => 'nullable',
        'channels.agency.id' => 'nullable|int',
        'channels.agency.name' => 'nullable|string',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('supports uuid', function () {
    $rules = [
        'foo' => ['required', 'uuid', 'exists:App\Models\Section,id'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('supports Rule::exists with uuid primary column', function () {
    $rules = [
        'foo' => ['required', Rule::exists('circles')],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params[0]->schema->toArray())->toBe([
        'type' => 'string',
    ]);
});

it('supports regex rule', function (string $rule, string $expectedPattern) {
    $rules = [
        'foo' => ['nullable', 'string', $rule],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params[0]->schema->toArray())->toBe([
        'type' => ['string', 'null'],
        'pattern' => $expectedPattern,
    ]);
})->with([
    ['regex:/^data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+\/=]+\z/', '^data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+\/=]+$'],
    ['regex:/^([0-9\s\-\+\(\)]*)$/', '^([0-9\s\-\+\(\)]*)$'],
]);

it('extract rules from object like rules heavy case', function () {
    $rules = [
        'channel' => 'required',
        'channel.publisher' => 'nullable|array',
        'channels.publisher.id' => 'nullable|int',
        'channels.publisher.name' => 'nullable|string',
        'channels.channel_url' => 'filled|url',
        'channels.agency' => 'nullable',
        'channels.agency.id' => 'nullable|int',
        'channels.agency.name' => 'nullable|string',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('extract rules from object like rules with explicit array', function () {
    $rules = [
        'channels.publisher' => 'array',
        'channels.publisher.id' => 'int',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    assertMatchesSnapshot(collect($params)->map->toArray()->all());
});

it('extract rules from object like rules with nullable array', function () {
    $rules = [
        'publisher' => 'nullable|array',
        'publisher.id' => 'nullable|int',
    ];

    $params = validationRulesToDocumentationWithDeep(($this->buildRulesToParameters)($rules));

    expect($params[0]->schema->toArray())->toBe([
        'type' => ['object', 'null'],
        'properties' => [
            'id' => ['type' => ['integer', 'null']],
        ],
    ]);
});

it('supports between rule', function () {
    $rules = [
        'foo' => 'between:36,42',
    ];

    $type = ($this->buildRulesToParameters)($rules)->handle()[0]->schema->type;

    expect($type->min)->toBe(36.0)
        ->and($type->max)->toBe(42.0);
});

it('supports exists rule', function () {
    $rules = [
        'email' => 'required|email|exists:users,email',
    ];

    $type = ($this->buildRulesToParameters)($rules)->handle()[0]->schema->type;

    expect($type)->toBeInstanceOf(StringType::class)
        ->and($type->format)->toBe('email');
});

it('supports image rule', function () {
    $rules = [
        'image' => 'required|image',
    ];

    $type = ($this->buildRulesToParameters)($rules)->handle()[0]->schema->type;

    expect($type)->toBeInstanceOf(StringType::class)
        ->and($type->contentMediaType)->toBe('application/octet-stream');
});

it('supports file rule', function () {
    $rules = [
        'file' => 'required|file',
    ];

    $type = ($this->buildRulesToParameters)($rules)->handle()[0]->schema->type;

    expect($type)->toBeInstanceOf(StringType::class)
        ->and($type->contentMediaType)->toBe('application/octet-stream');
});

it('documents file min rule as description instead of minLength', function ($rules) {
    $params = ($this->buildRulesToParameters)(['file' => $rules])->handle();

    expect($params[0]->description)->toBe('Minimum file size: 1024 kilobytes.')
        ->and($params[0]->schema->type->toArray())
        ->toMatchArray([
            'type' => 'string',
            'format' => 'binary',
            'contentMediaType' => 'application/octet-stream',
        ])
        ->not->toHaveKey('minLength');
})->with([
    'file first' => [['file', 'min:1024']],
    'min first' => [['min:1024', 'file']],
]);

it('documents file max rule as description instead of maxLength', function ($rules) {
    $params = ($this->buildRulesToParameters)(['file' => $rules])->handle();

    expect($params[0]->description)->toBe('Maximum file size: 4096 kilobytes.')
        ->and($params[0]->schema->type->toArray())
        ->toMatchArray([
            'type' => 'string',
            'format' => 'binary',
            'contentMediaType' => 'application/octet-stream',
        ])
        ->not->toHaveKey('maxLength');
})->with([
    'file first' => [['file', 'max:4096']],
    'max first' => [['max:4096', 'file']],
]);

it('documents file size rule as description instead of length constraints', function ($rules) {
    $params = ($this->buildRulesToParameters)(['file' => $rules])->handle();

    expect($params[0]->description)->toBe('File size must be 2048 kilobytes.')
        ->and($params[0]->schema->type->toArray())
        ->toMatchArray([
            'type' => 'string',
            'format' => 'binary',
            'contentMediaType' => 'application/octet-stream',
        ])
        ->not->toHaveKey('minLength')
        ->not->toHaveKey('maxLength');
})->with([
    'file first' => [['file', 'size:2048']],
    'size first' => [['size:2048', 'file']],
]);

it('documents file between rule as description instead of length constraints', function ($rules) {
    $params = ($this->buildRulesToParameters)(['file' => $rules])->handle();

    expect($params[0]->description)->toBe('File size must be between 1024 kilobytes and 4096 kilobytes.')
        ->and($params[0]->schema->type->toArray())
        ->toMatchArray([
            'type' => 'string',
            'format' => 'binary',
            'contentMediaType' => 'application/octet-stream',
        ])
        ->not->toHaveKey('minLength')
        ->not->toHaveKey('maxLength');
})->with([
    'file first' => [['file', 'between:1024,4096']],
    'between first' => [['between:1024,4096', 'file']],
]);

it('converts min rule into "minimum" for numeric fields', function () {
    $rules = [
        'num' => ['int', 'min:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\NumberType::class)
        ->toHaveKey('minimum', 8);
});

it('converts max rule into "maximum" for numeric fields', function () {
    $rules = [
        'num' => ['int', 'max:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\NumberType::class)
        ->toHaveKey('maximum', 8);
});

it('converts min rule into "minLength" for string fields', function () {
    $rules = [
        'str' => ['string', 'min:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveKey('minLength', 8);
});

it('converts max rule into "maxLength" for string fields', function () {
    $rules = [
        'str' => ['string', 'max:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveKey('maxLength', 8);
});

it('converts min rule into "minItems" for array fields', function () {
    $rules = [
        'num' => ['array', 'min:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\ArrayType::class)
        ->toHaveKey('minItems', 8);
});

it('converts max rule into "maxItems" for array fields', function () {
    $rules = [
        'num' => ['array', 'max:8'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\ArrayType::class)
        ->toHaveKey('maxItems', 8);
});

it('documents nullable uri rule', function () {
    $rules = [
        'page_url' => ['nullable', 'url'],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', 'uri')
        ->toHaveProperty('nullable', true);
});

it('documents required enum rule', function () {
    $rules = [
        'pizza.status' => ['required',  Rule::enum(StatusValidationEnum::class)],
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params[0]->schema->type->required)
        ->toBe(['status']);
});

it('documents root arrays', function () {
    $rules = [
        '*.parentId' => 'required|string',
        '*.childId' => 'string',
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect(($type = $params[0]->schema->type->toArray()))
        ->toBe([
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'parentId' => [
                        'type' => 'string',
                        'minLength' => 1,
                    ],
                    'childId' => [
                        'type' => 'string',
                    ],
                ],
                'required' => [
                    'parentId',
                ],
            ],
        ]);
});

it('documents date rule', function () {
    $rules = [
        'some_date' => 'date',
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', 'date-time');
});

it('documents date rule with Y-m-d format', function () {
    $rules = [
        'some_date' => 'date:Y-m-d',
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(1)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', 'date');
});

it('documents date_format rule with format', function () {
    $rules = [
        'some_date' => 'date_format:Y-m-d',
        'some_date_time' => 'date_format:Y-m-d H:i:s',
        'some_time' => 'date_format:H:i',
    ];

    $params = ($this->buildRulesToParameters)($rules)->handle();

    expect($params = collect($params)->all())
        ->toHaveCount(3)
        ->and($params[0]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', 'date')
        ->and($params[1]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', 'date-time')
        ->and($params[2]->schema->type)
        ->toBeInstanceOf(\Dedoc\Scramble\Support\Generator\Types\StringType::class)
        ->toHaveProperty('format', '');
});

it('supports prohibited if rule evaluation', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', ProhibitedIf_ValidationRulesDocumentingTest::class));

    expect($openApiDocument['paths']['/test']['get']['parameters'][0])->toBe([
        'name' => 'foo',
        'in' => 'query',
        'schema' => ['type' => 'string'],
    ]);
});
class ProhibitedIf_ValidationRulesDocumentingTest
{
    public function __invoke(Request $request)
    {
        $request->validate([
            'foo' => [
                Rule::prohibitedIf(
                    fn (): bool => ! $this->user()->can('create', Some::class)
                ),
            ],
        ]);
    }
}

it('supports evaluation of strings concatenated with class names', function () {
    $openApiDocument = generateForRoute(RouteFacade::put('test', function (Request $request) {
        $request->validate([
            'email' => 'required|string|lowercase|email|unique:'.\Dedoc\Scramble\Tests\Files\SampleUserModel::class,
        ]);
    }));

    expect($openApiDocument['paths']['/test']['put']['requestBody']['content']['application/json']['schema']['properties']['email'])->toBe([
        'type' => 'string',
        'format' => 'email',
    ]);
});

it('extracts rules from request->validate call', function () {
    RouteFacade::get('api/test', [ValidationRulesDocumenting_Test::class, 'index']);

    Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument);
});

it('extracts rules docs', function () {
    RouteFacade::get('api/test', [ValidationRulesWithDocs_Test::class, 'index']);

    Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument['paths']['/test']['get']['parameters']);
});

it('extracts rules docs from form request', function () {
    RouteFacade::get('api/test', [ValidationRulesWithDocsAndFormRequest_Test::class, 'index']);

    Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument['paths']['/test']['get']['parameters']);
});

it('moves a single @example from schema to parameter when transforming schema bag to parameters', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', [ValidationRulesWithSingleExampleOnParameterDocs_Test::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['parameters'][0])->toBe([
        'name' => 'foo',
        'in' => 'query',
        'required' => true,
        'schema' => ['type' => 'string', 'minLength' => 1],
        'example' => 'wow',
    ]);
});

class ValidationRulesWithSingleExampleOnParameterDocs_Test
{
    public function index(Request $request)
    {
        $request->validate([
            /**
             * @example wow
             */
            'foo' => ['required', 'string'],
        ]);
    }
}

it('keeps multiple @example values on schema when transforming schema bag to parameters', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', [ValidationRulesWithMultipleExamplesOnSchemaDocs_Test::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['parameters'][0])->toBe([
        'name' => 'foo',
        'in' => 'query',
        'required' => true,
        'schema' => [
            'type' => 'string',
            'examples' => ['wow', 'another'],
            'minLength' => 1,
        ],
    ]);
});

class ValidationRulesWithMultipleExamplesOnSchemaDocs_Test
{
    public function index(Request $request)
    {
        $request->validate([
            /**
             * @example wow
             * @example another
             */
            'foo' => ['required', 'string'],
        ]);
    }
}

it('extracts rules docs when using consts in form request', function ($action) {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', $action));

    expect($openApiDocument['paths']['/test']['get']['parameters'][0])->toBe([
        'name' => 'foo',
        'in' => 'query',
        'required' => true,
        'description' => 'A foo prop.',
        'schema' => ['type' => 'string', 'minLength' => 1],
        'example' => 'wow',
    ]);
})->with([
    [[FormRequestsValidationRulesWithConstsDocs_Test::class, 'index']],
    [[FormRequestsValidationRulesWithConstsDocs_Test::class, '_static']],
    [[FormRequestsValidationRulesWithConstsDocs_Test::class, '_self']],
]);

it('extracts rules from Validator::make facade call', function () {
    $openApiDocument = generateForRoute(function () {
        return RouteFacade::get('api/test', [ValidationFacadeRulesDocumenting_Test::class, 'index']);
    });

    assertMatchesSnapshot($openApiDocument);
});

it('extracts rules from Validator::make facade call on a chained request method call', function () {
    $openApiDocument = generateForRoute(function () {
        return RouteFacade::post('api/test', [ValidationFacadeRulesChainedRequestCall_Test::class, 'index']);
    });

    expect($openApiDocument['paths']['/test']['post']['requestBody']['content']['application/json']['schema'])
        ->toBe([
            'type' => 'object',
            'properties' => ['content' => ['type' => 'string', 'minLength' => 1]],
            'required' => ['content'],
        ]);
});

it('supports validation rules and form request at the same time', function () {
    RouteFacade::get('api/test', [ValidationRulesAndFormRequestAtTheSameTime_Test::class, 'index']);

    Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument);
});

class ValidationRulesDocumenting_Test
{
    /**
     * @return ValidationRulesDocumenting_TestResource
     */
    public function index(Request $request)
    {
        $request->validate([
            'content' => ['required', Rule::in('wow')],
        ]);

        return new ValidationRulesDocumenting_TestResource(12);
    }
}

class ValidationFacadeRulesDocumenting_Test
{
    public function index(Request $request)
    {
        Validator::make($request->all(), [
            'content' => ['required', Rule::in('wow')],
        ], attributes: []);
    }
}

class ValidationFacadeRulesChainedRequestCall_Test
{
    public function index(Request $request)
    {
        Validator::make($request->json()->all(), [
            'content' => ['required', 'string'],
        ]);
    }
}

class ValidationRulesDocumenting_TestResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => 1,
        ];
    }
}

class ValidationRulesAndFormRequestAtTheSameTime_Test
{
    public function index(ValidationRulesAndFormRequestAtTheSameTime_TestFormRequest $request)
    {
        $request->validate([
            'from_validate_call' => ['required', 'string'],
        ]);
    }
}

class ValidationRulesWithDocs_Test
{
    public function index(Request $request)
    {
        $request->validate([
            /**
             * A foo prop.
             *
             * @example wow
             */
            'foo' => ['required', 'string'],
            // A bar prop.
            'bar' => 'string',
            /**
             * A type redefined prop.
             *
             * @var int
             */
            'var' => ['required', 'string'],
        ]);
    }
}

class ValidationRulesWithDocsAndFormRequest_Test
{
    public function index(FormRequestWithDocs_TestFormRequest $request)
    {
        $request->validate([
            /**
             * A foo prop.
             *
             * @example wow
             */
            'foo' => ['required', 'string'],
        ]);
    }
}

class FormRequestsValidationRulesWithConstsDocs_Test
{
    const TEST = 'foo';

    public function index(Request $request)
    {
        $request->validate([
            /**
             * A foo prop.
             *
             * @example wow
             */
            FormRequestsValidationRulesWithConstsDocs_Test::TEST => ['required', 'string'],
        ]);
    }

    public function _static(Request $request)
    {
        $request->validate([
            /**
             * A foo prop.
             *
             * @example wow
             */
            static::TEST => ['required', 'string'],
        ]);
    }

    public function _self(Request $request)
    {
        $request->validate([
            /**
             * A foo prop.
             *
             * @example wow
             */
            self::TEST => ['required', 'string'],
        ]);
    }
}

class ValidationRulesAndFormRequestAtTheSameTime_TestFormRequest extends \Illuminate\Foundation\Http\FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        return [
            'from_form_request' => 'int',
        ];
    }
}

class FormRequestWithDocs_TestFormRequest extends \Illuminate\Foundation\Http\FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules()
    {
        return [
            // Wow, this is a comment!
            'from_form_request' => 'int',
        ];
    }
}

enum StatusValidationEnum: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case ARCHIVED = 'archived';
}

it('supports manual authentication info', function () {
    RouteFacade::get('api/test', [ControllerWithoutSecurity::class, 'index']);
    Scramble::routes(fn (Route $r) => $r->uri === 'api/test');

    Scramble::extendOpenApi(function (OpenApi $openApi) {
        $openApi->secure(
            ApiKeySecurityScheme::apiKey('query', 'api_token')
        );
    });
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument);
});
class ControllerWithoutSecurity
{
    /**
     * @unauthenticated
     */
    public function index() {}
}

it('extracts manual documentation for rules from request->validate call when rules are defined in a different method', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', ValidateCallDifferentMethodsRules_ValidationRulesDocumentingTest::class));

    expect($openApiDocument['paths']['/test']['get']['parameters'][0])
        ->toBe([
            'name' => 'foo',
            'in' => 'query',
            'required' => true,
            'description' => 'Nice parameter',
            'schema' => ['type' => 'string', 'minLength' => 1],
        ]);
});
class ValidateCallDifferentMethodsRules_ValidationRulesDocumentingTest
{
    public function __invoke(Request $request)
    {
        $request->validate((new ValidateCallDifferentMethodsRules_ValidationRulesDocumentingTest)->getRules());
    }

    public function getRules()
    {
        return [
            // Nice parameter
            'foo' => ['required', 'string'],
        ];
    }
}

it('extracts manual documentation for merged rules from request->validate call when rules are defined in a different method', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', ValidateCallMergedRules_ValidationRulesDocumentingTest::class));

    expect($openApiDocument['paths']['/test']['get']['parameters'])
        ->toBe([
            [
                'name' => 'foo',
                'in' => 'query',
                'required' => true,
                'description' => 'Nice parameter',
                'schema' => ['type' => 'string', 'minLength' => 1],
            ],
            [
                'name' => 'bar',
                'in' => 'query',
                'description' => 'Great parameter',
                'schema' => ['type' => 'integer'],
            ],
        ]);
});
class ValidateCallMergedRules_ValidationRulesDocumentingTest
{
    public function __invoke(Request $request)
    {
        $request->validate(array_merge(
            (new ValidateCallMergedRules_ValidationRulesDocumentingTest)->getFooRules(),
            (new ValidateCallMergedRules_ValidationRulesDocumentingTest)->getBarRules(),
        ));
    }

    public function getFooRules()
    {
        return [
            // Nice parameter
            'foo' => ['required', 'string'],
        ];
    }

    public function getBarRules()
    {
        return [
            // Great parameter
            'bar' => ['integer'],
        ];
    }
}

it('extracts manual documentation for rules in form request', function () {
    $openApiDocument = generateForRoute(fn () => RouteFacade::get('api/test', FormRequestRulesController_ValidationRulesDocumentingTest::class));

    expect($openApiDocument['paths']['/test']['get']['parameters'])
        ->toBe([
            [
                'name' => 'foo',
                'in' => 'query',
                'required' => true,
                'description' => 'Nice parameter',
                'schema' => ['type' => 'string', 'minLength' => 1],
            ],
            [
                'name' => 'bar',
                'in' => 'query',
                'description' => 'Great parameter',
                'schema' => ['type' => 'integer'],
            ],
        ]);
});
class FormRequestRulesController_ValidationRulesDocumentingTest
{
    public function __invoke(FormRequestRulesRequest_ValidationRulesDocumentingTest $request) {}
}
class FormRequestRulesRequest_ValidationRulesDocumentingTest
{
    public function rules()
    {
        $rules = [
            // Nice parameter
            'foo' => ['required', 'string'],
        ];

        return array_merge($rules, $this->getBarRules());
    }

    public function getBarRules()
    {
        return [
            // Great parameter
            'bar' => ['integer'],
        ];
    }
}

it('extracts rules when the action is used by few routes', function () {
    $routes = [
        RouteFacade::get('api/a', ValidateCallSameActionDifferentRoutes_ValidationRulesDocumentingTest::class),
        RouteFacade::get('api/b', ValidateCallSameActionDifferentRoutes_ValidationRulesDocumentingTest::class),
    ];

    Scramble::routes(fn (Route $r) => in_array($r, $routes, strict: true));
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    $expectedParameters = [[
        'name' => 'foo',
        'in' => 'query',
        'required' => true,
        'description' => 'Nice parameter',
        'schema' => ['type' => 'string', 'minLength' => 1],
    ]];

    expect($openApiDocument['paths']['/a']['get']['parameters'])
        ->toBe($expectedParameters)
        ->and($openApiDocument['paths']['/b']['get']['parameters'])
        ->toBe($expectedParameters);
});
class ValidateCallSameActionDifferentRoutes_ValidationRulesDocumentingTest
{
    public function __invoke(Request $request)
    {
        $request->validate([
            // Nice parameter
            'foo' => ['required', 'string'],
        ]);
    }
}
