<?php

use Dedoc\Scramble\Infer\Reflector\ClosureReflector;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Tests\Infer\stubs\Foo;

it('resolves a closure return type without overwriting its signature', function () {
    $closure = ClosureReflector::make(fn () => (new Foo)->foo())->getFunctionLikeDefinition();

    expect(app(Index::class)->getClassDefinition(Foo::class))->toBeNull()
        ->and($closure->getReturnType()->toString())->toBe('int(243)')
        ->and($closure->type->getReturnType())->toBeInstanceOf(MethodCallReferenceType::class);
});
