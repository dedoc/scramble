<?php

it('rebinds this method calls when a parent method is called on a child', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public function foo()
    {
        return $this->bar();
    }

    public function bar()
    {
        return 'a';
    }
}

class B extends A
{
    public function bar()
    {
        return 'b';
    }
}
PHP);

    $method = $result->getClassDefinition('A')->getMethodDefinition('foo');

    $child = $result->getClassDefinition('B');

    expect($method->withCalledClass($child)->getReturnType()->toString())->toBe('string(b)');
});

it('resolves an inherited private method call in its declaring class', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public function foo()
    {
        return $this->bar();
    }

    private function bar()
    {
        return 'a';
    }
}

class B extends A
{
    public function bar()
    {
        return 'b';
    }
}
PHP);

    $method = $result->getClassDefinition('B')->getMethodDefinition('foo');

    expect($method->getReturnType()->toString())->toBe('string(a)');
});

it('resolves a static method call through an inferred class string', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public static function foo()
    {
        $class = static::class;

        return $class::bar();
    }

    public static function bar()
    {
        return 'a';
    }
}
PHP);

    $method = $result->getClassDefinition('A')->getMethodDefinition('foo');

    expect($method->getReturnType()->toString())->toBe('string(a)');
});
