<?php

namespace Dedoc\Scramble\Tests\Infer\DefinitionBuilders;

use Dedoc\Scramble\Infer\DefinitionBuilders\FunctionLikeReflectionDefinitionBuilder;
use Dedoc\Scramble\Support\Type\TemplateType;
use ReflectionMethod;

test('builds the definition for is_null', function () {
    $def = (new FunctionLikeReflectionDefinitionBuilder('is_null'))->build();

    expect($def->type->toString())->toBe('(mixed): boolean');
});

test('builds the definition for phpstan-this-out', function () {
    $def = (new FunctionLikeReflectionDefinitionBuilder(
        'updateSelfOut',
        new ReflectionMethod(PhpstanThisOut_FunctionLikeReflectionDefinitionBuilderTest::class, 'updateSelfOut'),
        collect(['T' => new TemplateType('T')]),
    ))->build();

    expect($def->getSelfOutType()?->toString())->toBe('self<int>');
})->skip(fn () => ! method_exists(\PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode::class, 'getSelfOutTypeTagValues'));

test('keeps conditional return types unknown', function (string $method) {
    $def = (new FunctionLikeReflectionDefinitionBuilder(
        $method,
        new ReflectionMethod(ConditionalReturn_FunctionLikeReflectionDefinitionBuilderTest::class, $method),
    ))->build();

    expect($def->type->getReturnType()->toString())->toBe('unknown');
})->with(['parameterCondition', 'templateCondition']);

class ConditionalReturn_FunctionLikeReflectionDefinitionBuilderTest
{
    /**
     * @return ($name is null ? \Illuminate\Contracts\Auth\Factory : \Illuminate\Contracts\Auth\Guard)
     */
    public function parameterCondition(?string $name = null) {}

    /**
     * @template T
     *
     * @param  T  $value
     * @return (T is int ? int : string)
     */
    public function templateCondition($value) {}
}

/**
 * @template T
 */
class PhpstanThisOut_FunctionLikeReflectionDefinitionBuilderTest
{
    /**
     * @return $this
     *
     * @phpstan-this-out static<int>
     */
    public function updateSelfOut(): self
    {
        return $this;
    }
}
