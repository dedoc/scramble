<?php

use Dedoc\Scramble\Infer\Reflector\MethodReflector;
use Dedoc\Scramble\Tests\Infer\Reflector\Files\First;
use Dedoc\Scramble\Tests\Infer\Reflector\Files\Foo;
use Dedoc\Scramble\Tests\Infer\Reflector\Files\Second;
use PhpParser\Node\Expr\New_;
use PhpParser\NodeFinder;

it('gets method code from parent declaration', function () {
    $reflector = MethodReflector::make(Foo::class, 'foo');

    expect($reflector->getMethodCode())->toContain('return 1;');
});

it('gets method ast from declaration if line separator is cr', function () {
    $reflector = MethodReflector::make(Foo::class, 'foo');

    expect($reflector->getAstNode())->not->toBeNull();
});

it('resolves names of an identical method in another namespace against its own file', function () {
    $newClass = fn (string $class) => (new NodeFinder)
        ->findFirstInstanceOf(MethodReflector::make($class, 'make')->getAstNode(), New_::class)
        ->class->toString();

    expect([$newClass(First\Twin::class), $newClass(Second\Twin::class)])
        ->toBe([First\Target::class, Second\Target::class]);
});
