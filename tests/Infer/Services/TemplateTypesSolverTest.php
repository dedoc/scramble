<?php

namespace Dedoc\Scramble\Tests\Infer\Services;

use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\DefinitionBuilders\FunctionLikeReflectionDefinitionBuilder;
use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Infer\Services\TemplateTypesSolver;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;

it('preserves native callback hints when context is mixed', function (Type $hint) {
    $parameter = new TemplateType('TParameter', $hint);
    $callback = new FunctionType('callback', ['value' => $parameter], $parameter);
    $callback->templates = [$parameter];
    $definition = new FunctionLikeDefinition(new FunctionType('map', [
        'callback' => new FunctionType('callback', [new TemplateType('TValue')]),
    ]));

    $result = (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
        $callback, 0, $definition, ['TValue' => new MixedType],
    );

    expect($result->arguments['value']->toString())->toBe($hint->toString())
        ->and($result->returnType->toString())->toBe($hint->toString());
})->with([
    'object' => [new ObjectType('Product')],
    'array' => [new ArrayType],
]);

it('adds context type to callable arguments if needed for primitive parameters (foo_TemplateTypesSolverTest)', function (string $expression, string $expectedType) {
    $argumentType = (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
        argument: getStatementType($expression),
        nameOrPosition: 0,
        definition: (new FunctionLikeReflectionDefinitionBuilder('foo_TemplateTypesSolverTest', new \ReflectionFunction('Dedoc\Scramble\Tests\Infer\Services\foo_TemplateTypesSolverTest')))->build(),
        templates: [],
    );

    expect($argumentType->toString())->toBe($expectedType);
})->with([
    ['fn ($arg) => $arg', '(string): string'],
    ['fn (int $arg) => $arg', '(int): int'],
    ['fn (int $arg) => 42', '(int): int(42)'],
]);
/**
 * @param  callable(string): string  $p
 */
function foo_TemplateTypesSolverTest($p) {}

it('adds context type to callable arguments if needed for union nullable parameters (fooNullable_TemplateTypesSolverTest)', function (string $expression, string $expectedType) {
    $argumentType = (new TemplateTypesSolver)->addContextTypesToTypelessParametersOfCallableArgument(
        argument: getStatementType($expression),
        nameOrPosition: 0,
        definition: (new FunctionLikeReflectionDefinitionBuilder('fooNullable_TemplateTypesSolverTest', new \ReflectionFunction('Dedoc\Scramble\Tests\Infer\Services\fooNullable_TemplateTypesSolverTest')))->build(),
        templates: [],
    );

    expect($argumentType->toString())->toBe($expectedType);
})->with([
    ['fn ($arg) => $arg', '(string): string'],
    ['fn (int $arg) => $arg', '(int): int'],
    ['fn (int $arg) => 42', '(int): int(42)'],
]);
/**
 * @param  null|(callable(string): string)  $p
 */
function fooNullable_TemplateTypesSolverTest($p) {}

it('accepts this parameter', function () {
    Scramble::infer()
        ->configure()
        ->buildDefinitionsUsingReflectionFor([
            Foo_TemplateTypesSolverTest::class,
        ]);

    $type = new Generic(Foo_TemplateTypesSolverTest::class, [new LiteralIntegerType(42)]);

    $callCallbackType = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope,
            new MethodCallReferenceType($type, 'callCallback', [
                getUnresolvedStatementType('fn ($d) => $d->getT()'),
            ])
        );

    expect($callCallbackType->toString())->toBe('int(42)');
});
/**
 * @template T
 */
class Foo_TemplateTypesSolverTest
{
    /**
     * @return T
     */
    public function getT() {}

    /**
     * @template TData
     *
     * @param  callable($this): TData  $cb
     * @return TData
     */
    public function callCallback($cb) {}
}
