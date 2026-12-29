<?php

namespace Dedoc\Scramble\Tests\Support\OperationExtensions\RulesExtractor;

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\RuleTransformers\AcceptedRule;
use Dedoc\Scramble\RuleTransformers\EnumRule;
use Dedoc\Scramble\RuleTransformers\InRule;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\OperationExtensions\RulesEvaluator\TypeToRules;
use Dedoc\Scramble\Support\RuleTransforming\RuleSetToSchemaTransformer;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\File;

beforeEach(function () {
    $this->openApiTransformer = app(TypeTransformer::class, [
        'context' => new OpenApiContext(new OpenApi('3.1.0'), $config = new GeneratorConfig),
    ]);

    $this->transformer = new RuleSetToSchemaTransformer(
        $this->openApiTransformer,
        $config->ruleTransformers,
    );
});

test('inferred regex rule preserves alternation in the schema pattern', function () {
    $type = getVariableTypeAfter('$rules = ["string", "regex:/^(foo|bar)$/"];', 'rules');

    $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

    expect($schema->toArray())->toBe(['type' => 'string', 'pattern' => '^(foo|bar)$']);
});

describe(EnumRule::class, function () {
    test('inferred enum rule filters cases', function (string $setter) {
        $type = getVariableTypeAfter('$rules = [\\'.Rule::class.'::enum(\\'.Enum_RuleSetToSchemaTransformerTest::class.'::class)->'.$setter.'];', 'rules');

        $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

        expect($schema->toArray())->toBe(['type' => 'string', 'const' => 'foo']);
    })->with([
        'only' => ['only([\\'.Enum_RuleSetToSchemaTransformerTest::class.'::FOO])'],
        'except' => ['except(\\'.Enum_RuleSetToSchemaTransformerTest::class.'::BAR)'],
    ]);

    test('inferred enum rule', function () {
        $type = getVariableTypeAfter('$rules = [\\'.Rule::class.'::enum(\\'.Enum_RuleSetToSchemaTransformerTest::class.'::class)];', 'rules');

        $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

        expect($schema->toArray())->toBe(['$ref' => '#/components/schemas/Enum_RuleSetToSchemaTransformerTest'])
            ->and($this->openApiTransformer->getComponents()->getSchema('Enum_RuleSetToSchemaTransformerTest')->toArray())
            ->toBe([
                'type' => 'string',
                'enum' => ['foo', 'bar'],
            ]);
    });

    test('enum rule', function () {
        $rules = [Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe(['$ref' => '#/components/schemas/Enum_RuleSetToSchemaTransformerTest'])
            ->and($this->openApiTransformer->getComponents()->getSchema('Enum_RuleSetToSchemaTransformerTest')->toArray())
            ->toBe([
                'type' => 'string',
                'enum' => ['foo', 'bar'],
            ]);
    });

    test('enum rule with only', function () {
        $rules = [
            Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)->only([
                Enum_RuleSetToSchemaTransformerTest::FOO,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'const' => 'foo',
            ]);
    })->skip(! method_exists(Enum::class, 'only'));

    test('enum rule with only keeps case descriptions', function () {
        config()->set('scramble.enum_cases_description_strategy', 'description');

        $rules = [
            Rule::enum(DocumentedEnum_RuleSetToSchemaTransformerTest::class)->only([
                DocumentedEnum_RuleSetToSchemaTransformerTest::FOO,
                DocumentedEnum_RuleSetToSchemaTransformerTest::BAR,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'type' => 'string',
            'description' => <<<'EOF'
| |
|---|
| `foo` <br/> Foo case description. |
| `bar` <br/> Bar case description. |
EOF,
            'enum' => ['foo', 'bar'],
        ]);
    })->skip(! method_exists(Enum::class, 'only'));

    test('enum rule with except', function () {
        $rules = [
            Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)->except([
                Enum_RuleSetToSchemaTransformerTest::FOO,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'const' => 'bar',
            ]);
    })->skip(! method_exists(Enum::class, 'except'));

    test('enum rule with except keeps case descriptions', function () {
        config()->set('scramble.enum_cases_description_strategy', 'description');

        $rules = [
            Rule::enum(DocumentedEnum_RuleSetToSchemaTransformerTest::class)->except([
                DocumentedEnum_RuleSetToSchemaTransformerTest::BAZ,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'type' => 'string',
            'description' => <<<'EOF'
| |
|---|
| `foo` <br/> Foo case description. |
| `bar` <br/> Bar case description. |
EOF,
            'enum' => ['foo', 'bar'],
        ]);
    })->skip(! method_exists(Enum::class, 'except'));

    test('enum rule with only keeps case descriptions as extension', function () {
        config()->set('scramble.enum_cases_description_strategy', 'extension');

        $rules = [
            Rule::enum(DocumentedEnum_RuleSetToSchemaTransformerTest::class)->only([
                DocumentedEnum_RuleSetToSchemaTransformerTest::FOO,
                DocumentedEnum_RuleSetToSchemaTransformerTest::BAR,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'type' => 'string',
            'enum' => ['foo', 'bar'],
            'x-enumDescriptions' => [
                'foo' => 'Foo case description.',
                'bar' => 'Bar case description.',
            ],
        ]);
    })->skip(! method_exists(Enum::class, 'only'));

    test('nullable enum rule', function () {
        $rules = ['nullable', new Enum(Enum_RuleSetToSchemaTransformerTest::class)];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'anyOf' => [
                ['$ref' => '#/components/schemas/Enum_RuleSetToSchemaTransformerTest'],
                ['type' => 'null'],
            ],
        ])
            ->and($this->openApiTransformer->getComponents()->getSchema('Enum_RuleSetToSchemaTransformerTest')->toArray())
            ->toBe([
                'type' => 'string',
                'enum' => ['foo', 'bar'],
            ]);
    });

    test('nullable enum rule with only', function () {
        $rules = [
            'nullable',
            (new Enum(Enum_RuleSetToSchemaTransformerTest::class))->only([
                Enum_RuleSetToSchemaTransformerTest::FOO,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'type' => ['string', 'null'],
            'enum' => ['foo', null],
        ]);
    })->skip(! method_exists(Enum::class, 'only'));

    test('enum rule with array type places enum on items', function () {
        $rules = ['array', Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'array',
                'items' => [
                    '$ref' => '#/components/schemas/Enum_RuleSetToSchemaTransformerTest',
                ],
            ]);
    });

    test('enum rule with only and array type places enum on items', function () {
        $rules = [
            'array',
            Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)->only([
                Enum_RuleSetToSchemaTransformerTest::FOO,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'const' => 'foo',
                ],
            ]);
    })->skip(! method_exists(Enum::class, 'only'));

    test('enum rule with except and array type places enum on items', function () {
        $rules = [
            'array',
            Rule::enum(Enum_RuleSetToSchemaTransformerTest::class)->except([
                Enum_RuleSetToSchemaTransformerTest::FOO,
            ]),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'const' => 'bar',
                ],
            ]);
    })->skip(! method_exists(Enum::class, 'except'));
});

describe(InRule::class, function () {
    test('in rule respects the field type', function (string|array $rules, string $type, array $enum) {
        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe(['type' => $type, 'enum' => $enum]);
    })->with([
        'integer factory' => [['integer', Rule::in([1, 2])], 'integer', [1, 2]],
        'integer' => ['integer|in:1,2', 'integer', [1, 2]],
        'numeric' => ['numeric|in:1.5,2.5', 'number', [1.5, 2.5]],
        'reversed' => ['in:-1,0|integer', 'integer', [-1, 0]],
        'string' => ['string|in:1,2', 'string', ['1', '2']],
        'no truncation' => ['integer|in:1,2.5,abc', 'integer', [1, '2.5', 'abc']],
        'no rounding' => ['numeric|in:1,9223372036854775808,1.00000000000000001', 'number', [1, '9223372036854775808', '1.00000000000000001']],
    ]);

    test('in rule respects the field type of array items', function () {
        $array = new ArrayType;
        $array->items = new IntegerType;

        $schema = $this->transformer->transform('in:1,2', $array);

        expect($schema->toArray()['items'])->toBe(['type' => 'integer', 'enum' => [1, 2]]);
    });

    test('string in rule keeps its existing parameter handling', function () {
        $schema = $this->transformer->transform(['in:"a,b","say ""hello"" now"']);

        expect($schema->toArray())->toBe([
            'type' => 'string',
            'enum' => ['a,b', 'say "hello" now'],
        ]);
    });

    test('inferred in rule', function (string $expression, array $values) {
        $type = getVariableTypeAfter('$rules = ['.$expression.'];', 'rules');

        $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

        expect($schema->toArray())->toBe(['type' => 'string', 'enum' => $values]);
    })->with([
        'factory' => ['\\'.Rule::class.'::in(["a", "b"])', ['a', 'b']],
        'constructor' => ['new \\Illuminate\\Validation\\Rules\\In("a", "b")', ['a', 'b']],
        'numeric values' => ['\\'.Rule::class.'::in([1, 2])', ['1', '2']],
        'enum cases' => ['\\'.Rule::class.'::in([\\'.Enum_RuleSetToSchemaTransformerTest::class.'::FOO, \\'.Enum_RuleSetToSchemaTransformerTest::class.'::BAR])', ['foo', 'bar']],
        'quotes and commas' => ['\\'.Rule::class.'::in([\'"a"\', \'b,c\'])', ['"a"', 'b,c']],
    ]);

    test('inferred in rule leaves the schema unchanged for unknown values', function () {
        $type = getVariableTypeAfter('$rules = ["integer", \\'.Rule::class.'::in($unknown)];', 'rules');

        $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

        expect($schema->toArray())->toBe(['type' => 'integer']);
    });

    test('inferred in rule applies values to array items', function () {
        $type = getVariableTypeAfter('$rules = ["array", \\'.Rule::class.'::in(["a", "b"])];', 'rules');

        $schema = $this->transformer->transform((new TypeToRules)->evaluate($type));

        expect($schema->toArray())->toBe([
            'type' => 'array',
            'items' => ['type' => 'string', 'enum' => ['a', 'b']],
        ]);
    });

    test('in rule', function () {
        $rules = [Rule::in(['a', 'b'])];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'enum' => ['a', 'b'],
            ]);
    });

    test('in rule with array type places enum on items', function () {
        $rules = ['array', Rule::in(['a', 'b', 'c'])];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'array',
                'items' => [
                    'type' => 'string',
                    'enum' => ['a', 'b', 'c'],
                ],
            ]);
    });
});

describe(AcceptedRule::class, function () {
    test('accepted rule', function () {
        $rules = ['accepted'];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())->toBe([
            'enum' => ['yes', 'on', '1', 1, 'true', true],
        ]);
    });
});

describe(File::class, function () {
    test('file rule', function () {
        $rules = [File::types(['pdf'])->min(1024)->max(12 * 1024)];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
                'description' => 'File size must be between 1024 kilobytes and 12288 kilobytes.',
            ]);
    });

    test('file min rule', function ($rules) {
        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
                'description' => 'Minimum file size: 1024 kilobytes.',
            ]);
    })->with([
        'file first' => [['file', 'min:1024']],
        'min first' => [['min:1024', 'file']],
    ]);

    test('file max rule', function ($rules) {
        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
                'description' => 'Maximum file size: 4096 kilobytes.',
            ]);
    })->with([
        'file first' => [['file', 'max:4096']],
        'max first' => [['max:4096', 'file']],
    ]);

    test('file size rule', function ($rules) {
        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
                'description' => 'File size must be 2048 kilobytes.',
            ]);
    })->with([
        'file first' => [['file', 'size:2048']],
        'size first' => [['size:2048', 'file']],
    ]);

    test('file between rule', function ($rules) {
        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
                'description' => 'File size must be between 1024 kilobytes and 4096 kilobytes.',
            ]);
    })->with([
        'file first' => [['file', 'between:1024,4096']],
        'between first' => [['between:1024,4096', 'file']],
    ]);

    test('image file rule', function () {
        $rules = [
            File::image()->dimensions(
                Rule::dimensions()->maxWidth(1000)->maxHeight(500),
            ),
        ];

        $schema = $this->transformer->transform($rules);

        expect($schema->toArray())
            ->toBe([
                'type' => 'string',
                'format' => 'binary',
                'contentMediaType' => 'application/octet-stream',
            ]);
    });
});

enum Enum_RuleSetToSchemaTransformerTest: string
{
    case FOO = 'foo';
    case BAR = 'bar';
}

enum DocumentedEnum_RuleSetToSchemaTransformerTest: string
{
    /**
     * Foo case description.
     */
    case FOO = 'foo';
    /**
     * Bar case description.
     */
    case BAR = 'bar';
    /**
     * Baz case description.
     */
    case BAZ = 'baz';
}
