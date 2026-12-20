<?php

use Dedoc\Scramble\Diagnostics\DiagnosticSeverity;
use Dedoc\Scramble\Diagnostics\ValidationRules\Vr004UnsupportedRegexDiagnostic;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\RulesToParameters;
use Dedoc\Scramble\Support\RuleTransforming\RuleSetToSchemaTransformer;

/**
 * @param  array<string, mixed>  $rules
 * @return array{0: OpenApiContext, 1: array<int, mixed>}
 */
function transformRulesWithDiagnostics(array $rules): array
{
    $context = new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig);
    $transformer = app()->make(TypeTransformer::class, ['context' => $context]);

    $parameters = (new RulesToParameters($rules, [], $transformer))->handle();

    return [$context, $parameters];
}

it('reports VR004 when a regex rule cannot become a JSON Schema pattern', function (string $regex) {
    [$context, $parameters] = transformRulesWithDiagnostics([
        'code' => ['required', 'string', 'regex:'.$regex],
    ]);

    $diagnostic = $context->diagnostics->all()->sole();

    expect($parameters[0]->schema->toArray())->not->toHaveKey('pattern')
        ->and($diagnostic)->toBeInstanceOf(Vr004UnsupportedRegexDiagnostic::class)
        ->and($diagnostic->code())->toBe('VR004')
        ->and($diagnostic->severity())->toBe(DiagnosticSeverity::Warning)
        ->and($diagnostic->message())->toBe('Cannot document `regex` rule of `code` as a JSON Schema pattern')
        ->and($diagnostic->tip())->toBe('The expression `'.$regex.'` uses PCRE features that ECMA-262 does not support, so the `pattern` keyword is omitted.')
        ->and($diagnostic->key())->toBe('VR004|code|'.$regex);
})->with([
    'positive lookbehind' => ['/(?<=a)b/'],
    'negative lookbehind' => ['/(?<!a)b/'],
    'conditional' => ['/(?(1)a|b)/'],
    'backtracking verb' => ['/(*FAIL)/'],
    'inline flag' => ['/(?i)ab/'],
    'normalization failure' => ['//'],
]);

it('reports VR004 once per field and regex combination', function () {
    [$context] = transformRulesWithDiagnostics([
        'first' => ['string', 'regex:/(?<=a)b/', 'regex:/(?<=a)b/'],
        'second' => ['string', 'regex:/(?<=a)b/', 'regex:/(?i)ab/'],
    ]);

    expect($context->diagnostics->all())->toHaveCount(3)
        ->and($context->diagnostics->all()->map->key()->values()->all())->toBe([
            'VR004|first|/(?<=a)b/',
            'VR004|second|/(?<=a)b/',
            'VR004|second|/(?i)ab/',
        ]);
});

it('does not report VR004 for a convertible regex rule', function () {
    [$context, $parameters] = transformRulesWithDiagnostics([
        'code' => ['required', 'string', 'regex:/^a+$/'],
    ]);

    expect($parameters[0]->schema->toArray())->toBe([
        'type' => 'string',
        'pattern' => '^a+$',
    ])->and($context->diagnostics->all())->toBeEmpty();
});

it('reports VR004 from a standalone rule set transformer', function () {
    $context = new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig);
    $transformer = app()->make(TypeTransformer::class, ['context' => $context]);

    $schema = (new RuleSetToSchemaTransformer($transformer, $context->config->ruleTransformers))
        ->transform(['string', 'regex:/(?<=a)b/']);

    expect($schema->toArray())->toBe(['type' => 'string'])
        ->and($context->diagnostics->all()->sole())->toBeInstanceOf(Vr004UnsupportedRegexDiagnostic::class);
});
