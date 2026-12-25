<?php

namespace Dedoc\Scramble\Tests\Infer\DefinitionBuilders;

use Dedoc\Scramble\Infer\DefinitionBuilders\FunctionLikeReflectionDefinitionBuilder;
use Dedoc\Scramble\Support\Type\TemplateType;
use ReflectionMethod;

test('builds the definition for is_null', function () {
    $def = (new FunctionLikeReflectionDefinitionBuilder('is_null'))->build();

    expect($def->type->toString())->toBe('(mixed): boolean');
    expect($def->isStatic)->toBeFalse();
});

test('preserves reflected method staticness', function (string $methodName, bool $isStatic) {
    $def = (new FunctionLikeReflectionDefinitionBuilder(
        $methodName,
        new ReflectionMethod(PhpstanThisOut_FunctionLikeReflectionDefinitionBuilderTest::class, $methodName),
    ))->build();

    expect($def->isStatic)->toBe($isStatic);
})->with([
    'static method' => ['staticMethod', true],
    'instance method' => ['updateSelfOut', false],
]);

test('builds the definition for phpstan-this-out', function () {
    $def = (new FunctionLikeReflectionDefinitionBuilder(
        'updateSelfOut',
        new ReflectionMethod(PhpstanThisOut_FunctionLikeReflectionDefinitionBuilderTest::class, 'updateSelfOut'),
        collect(['T' => new TemplateType('T')]),
    ))->build();

    expect($def->getSelfOutType()?->toString())->toBe('self<int>');
})->skip(fn () => ! method_exists(\PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode::class, 'getSelfOutTypeTagValues'));

/**
 * @template T
 */
class PhpstanThisOut_FunctionLikeReflectionDefinitionBuilderTest
{
    public static function staticMethod(): void {}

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
