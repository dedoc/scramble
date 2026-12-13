<?php

use Dedoc\Scramble\Infer\Reflector\PropertyReflector;
use Dedoc\Scramble\Tests\Infer\Reflector\Files\First;
use Dedoc\Scramble\Tests\Infer\Reflector\Files\Second;

it('resolves names in the default of an identical property in another namespace against its own file', function () {
    $default = fn (string $class) => PropertyReflector::make($class, 'target')->getAstNode()->props[0]->default->class->toString();

    expect([$default(First\Twin::class), $default(Second\Twin::class)])
        ->toBe([First\Target::class, Second\Target::class]);
});
