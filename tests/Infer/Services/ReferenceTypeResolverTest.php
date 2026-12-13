<?php

use Dedoc\Scramble\Infer\Analyzer\ClassAnalyzer;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\DefinitionBuilders\FunctionLikeAstDefinitionBuilder;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\AbstractType;
use Dedoc\Scramble\Support\Type\Contracts\LateResolvingType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Reference\CallableCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\MethodCallReferenceType;
use Dedoc\Scramble\Support\Type\Reference\PropertyFetchReferenceType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Tests\Files\SampleUserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

beforeEach(function () {
    $this->index = app(Index::class);

    $this->classAnalyzer = new ClassAnalyzer($this->index);

    $this->resolver = new ReferenceTypeResolver($this->index);
});

/*
 * Late static binding
 */
it('infers static class fetch through multiple levels of inheritance', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public static function foo()
    {
        return static::class;
    }
}

class B extends A {}

class C extends B {}
PHP);

    expect($result->getClassDefinition('A')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<A>')
        ->and($result->getClassDefinition('B')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<B>')
        ->and($result->getClassDefinition('C')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<C>');
});

it('infers static class fetch through multiple levels of inheritance with B parent override', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public static function foo()
    {
        return static::class;
    }
}

class B extends A
{
    public static function foo()
    {
        return parent::foo();
    }
}

class C extends B {}
PHP);

    expect($result->getClassDefinition('A')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<A>')
        ->and($result->getClassDefinition('B')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<B>')
        ->and($result->getClassDefinition('C')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<C>');
});

it('infers static class fetch through multiple levels of inheritance with B override', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public static function foo()
    {
        return static::class;
    }
}

class B extends A
{
    public static function foo()
    {
        return A::foo();
    }
}

class C extends B {}
PHP);

    expect($result->getClassDefinition('A')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<A>')
        ->and($result->getClassDefinition('B')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<A>')
        ->and($result->getClassDefinition('C')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<A>');
});

it('infers self class fetch', function () {
    $result = analyzeFile(<<<'PHP'
<?php

class A
{
    public static function foo()
    {
        return self::bar();
    }

    public static function baz()
    {
        return static::bar();
    }

    public static function bar()
    {
        return static::class;
    }
}

class B extends A
{
    public static function bar()
    {
        return 42;
    }
}
PHP);

    expect($result->getClassDefinition('B')->getMethodDefinition('foo')->getReturnType()->toString())->toBe('class-string<B>')
        ->and($result->getClassDefinition('B')->getMethodDefinition('baz')->getReturnType()->toString())->toBe('int(42)');
});

it('binds a cached parent method to a child without changing the original result', function () {
    $foo = $this->index->getClass(Parent_ReferenceTypeResolverTest::class)->getMethodDefinition('foo');
    $parentResult = $foo->getReturnType()->toString();
    $child = $this->index->getClass(Child_ReferenceTypeResolverTest::class);
    $bound = $foo->withCalledClass($child);

    expect($parentResult)->toBe('class-string<'.Parent_ReferenceTypeResolverTest::class.'>')
        ->and($bound->getReturnType()->toString())->toBe('class-string<'.$child->name.'>')
        ->and($foo->getReturnType()->toString())->toBe($parentResult);
});

it('preserves late static binding when calling an overridden method via parent', function () {
    $type = getStatementType(Child_ReferenceTypeResolverTest::class.'::foo()');

    expect($type->toString())->toBe('class-string<'.Child_ReferenceTypeResolverTest::class.'>');
});

class Parent_ReferenceTypeResolverTest
{
    public static function foo()
    {
        return static::class;
    }
}

class Child_ReferenceTypeResolverTest extends Parent_ReferenceTypeResolverTest
{
    public static function foo()
    {
        return parent::foo();
    }
}

it('preserves late static binding when the parent calls another method via static', function () {
    $child = getStatementType(ForwardingChild_ReferenceTypeResolverTest::class.'::foo()');
    $sibling = getStatementType(ForwardingSibling_ReferenceTypeResolverTest::class.'::foo()');

    expect($child->toString())->toBe('class-string<'.ForwardingChild_ReferenceTypeResolverTest::class.'>')
        ->and($sibling->toString())->toBe('class-string<'.ForwardingSibling_ReferenceTypeResolverTest::class.'>');
});

class ForwardingParent_ReferenceTypeResolverTest
{
    public static function foo()
    {
        return static::bar();
    }

    public static function bar()
    {
        return static::class;
    }
}

class ForwardingChild_ReferenceTypeResolverTest extends ForwardingParent_ReferenceTypeResolverTest
{
    public static function foo()
    {
        return parent::foo();
    }
}

class ForwardingSibling_ReferenceTypeResolverTest extends ForwardingParent_ReferenceTypeResolverTest {}

/*
 * New calls
 */
it('infers new calls on parent class', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['newSelfCall', 'Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo'],
    ['newStaticCall', 'Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo'],
]);

it('infers new calls on child class', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['newSelfCall', 'Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo'],
    ['newStaticCall', 'Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar<string(foo)>'],
    ['newParentCall', 'Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo'],
]);

it('preserves constructor generics through a static factory and late static binding', function (string $class) {
    $type = getStatementType($class.'::make("hello")');

    expect($type->toString())->toBe($class.'<string(hello)>');
})->with([
    StaticFactory_ReferenceTypeResolverTest::class,
    ChildStaticFactory_ReferenceTypeResolverTest::class,
]);

it('preserves constructor generics through a static factory declared to return self', function () {
    $class = StaticFactory_ReferenceTypeResolverTest::class;

    $type = getStatementType($class.'::makeSelf("hello")');

    expect($type->toString())->toBe($class.'<string(hello)>');
});

it('preserves constructor generics through a static factory declared to return parent', function (string $class) {
    $type = getStatementType($class.'::makeParent("hello")');

    expect($type->toString())->toBe(StaticFactory_ReferenceTypeResolverTest::class.'<string(hello)>');
})->with([
    ChildStaticFactory_ReferenceTypeResolverTest::class,
    GrandchildStaticFactory_ReferenceTypeResolverTest::class,
]);

class StaticFactory_ReferenceTypeResolverTest
{
    public $value;

    public function __construct($value)
    {
        $this->value = $value;
    }

    public static function make($value): static
    {
        return new static($value);
    }

    public static function makeSelf($value): self
    {
        return new self($value);
    }
}

class ChildStaticFactory_ReferenceTypeResolverTest extends StaticFactory_ReferenceTypeResolverTest
{
    public static function makeParent($value): parent
    {
        return new parent($value);
    }
}

class GrandchildStaticFactory_ReferenceTypeResolverTest extends ChildStaticFactory_ReferenceTypeResolverTest {}

/*
 * Method calls
 */
it('support method calls on unions', function () {
    $union = Union::wrap([
        new ObjectType(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class),
        new ObjectType(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo::class),
    ]);

    $result = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new MethodCallReferenceType(
        $union,
        'someMethod',
        []
    ));

    expect($result->toString())->toBe('string(bar)|string(foo)');
});

it('support method calls on unions with null', function () {
    $union = Union::wrap([
        new ObjectType(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class),
        new NullType,
    ]);

    $result = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new MethodCallReferenceType(
        $union,
        'someMethod',
        []
    ));

    expect($result->toString())->toBe('string(bar)');
});

it('resolves a captured method call only once across closures', function () {
    $counter = new CountingMethodExtension_ReferenceTypeResolverTest;
    $callbacks = implode(",\n", array_fill(0, 100, '            fn () => $computed'));

    $result = analyzeFile(<<<PHP
<?php

class ComputeService_ReferenceTypeResolverTest
{
    public function compute(): int
    {
        return 42;
    }
}

class Consumer_ReferenceTypeResolverTest
{
    public function callbacks(): array
    {
        \$computed = (new ComputeService_ReferenceTypeResolverTest)->compute();

        return [
{$callbacks}
        ];
    }
}
PHP, [$counter]);

    $method = $result->getClassDefinition('Consumer_ReferenceTypeResolverTest')->getMethodDefinition('callbacks');

    expect($counter->computeTypeResolutions)->toBe(0);

    $method->getReturnType();

    expect($counter->computeTypeResolutions)->toBe(1);
});

class CountingMethodExtension_ReferenceTypeResolverTest implements MethodReturnTypeExtension
{
    public int $computeTypeResolutions = 0;

    public function shouldHandle(ObjectType $type): bool
    {
        return $type->name === 'ComputeService_ReferenceTypeResolverTest';
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        if ($event->name === 'compute') {
            $this->computeTypeResolutions++;
        }

        return null;
    }
}

it('prunes union members when method does not exist on known class', function () {
    $type = getStatementType(
        '(new '.ReferenceTypeResolverUnionServiceTest::class.'())->get(true)->orderBy("name")'
    );

    expect($type->toString())->toBe(
        'Illuminate\Database\Eloquent\Builder<'.SampleUserModel::class.'>'
    );
})->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('infers paginator type through union service builder chain', function () {
    $type = getStatementType(
        '(new '.ReferenceTypeResolverUnionServiceTest::class.'())->get(true)->orderBy("name")->paginate(4)'
    );

    expect($type->toString())->toBe(
        'Illuminate\Pagination\LengthAwarePaginator<int, '.SampleUserModel::class.'>'
    );
})->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('supports nullsafe method call', function () {
    $result = analyzeFile(<<<'EOD'
<?php

class Foo {
    public function foo () {
        return 42;
    }
}
EOD);

    $type = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope($result->index),
            new MethodCallReferenceType(
                Union::wrap([
                    new ObjectType('Foo'),
                    new NullType,
                ]),
                'foo',
                [],
                isNullsafe: true,
            )
        );

    expect($type->toString())->toBe('int(42)|null');
});

it('supports deep nullsafe call chain', function () {
    $result = analyzeFile(<<<'EOD'
<?php

class Foo {
    public function slf () {
        return $this;
    }
    public function foo () {
        return 42;
    }
}
EOD);

    $type = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope($result->index),
            // $obj?->slf()->slf()->foo()
            new MethodCallReferenceType(
                new MethodCallReferenceType(
                    new MethodCallReferenceType(
                        Union::wrap([
                            new ObjectType('Foo'),
                            new NullType,
                        ]),
                        'slf',
                        [],
                        isNullsafe: true,
                    ),
                    'slf',
                    [],
                ),
                'foo',
                [],
            )
        );

    expect($type->toString())->toBe('int(42)|null');
});

it('supports deep nullsafe call chain when callee is not nullable for sure', function () {
    $result = analyzeFile(<<<'EOD'
<?php

class Foo {
    public function slf () {
        return $this;
    }
    public function foo () {
        return 42;
    }
}
EOD);

    $type = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope($result->index),
            // $obj?->slf()->slf()->foo()
            new MethodCallReferenceType(
                new MethodCallReferenceType(
                    new MethodCallReferenceType(
                        new ObjectType('Foo'),
                        'slf',
                        [],
                        isNullsafe: true,
                    ),
                    'slf',
                    [],
                ),
                'foo',
                [],
            )
        );

    expect($type->toString())->toBe('int(42)');
});

class ReferenceTypeResolverUnionServiceTest
{
    /**
     * @return (Builder<SampleUserModel>|EloquentCollection<int, SampleUserModel>)
     */
    public function get(bool $toBuilder): Builder|EloquentCollection
    {
        $query = SampleUserModel::query();

        return $toBuilder ? $query : $query->get();
    }
}

/*
 * Callable calls
 */
it('support callable calls on unions with non-callable member', function () {
    $union = Union::wrap([
        new FunctionType('_', returnType: new LiteralStringType('foo')),
        new \Dedoc\Scramble\Support\Type\IntegerType,
    ]);

    $result = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new CallableCallReferenceType(
        $union,
        []
    ));

    expect($result->toString())->toBe('string(foo)');
});

/*
 * Property fetches
 */
it('support property fetches on unions with null', function () {
    $union = Union::wrap([
        new ObjectType(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class),
        new NullType,
    ]);

    $result = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new PropertyFetchReferenceType(
        $union,
        'prop',
    ));

    expect($result->toString())->toBe('string');
});

it('support property fetches on unions with int', function () {
    $union = Union::wrap([
        new ObjectType(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class),
        new \Dedoc\Scramble\Support\Type\IntegerType,
    ]);

    $result = ReferenceTypeResolver::getInstance()->resolve(new GlobalScope, new PropertyFetchReferenceType(
        $union,
        'prop',
    ));

    expect($result->toString())->toBe('string');
});

/*
 * Static method calls (should work the same for both static and non-static methods)
 */
it('infers static method calls on parent class', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['selfMethodCall', 'string(foo)'],
    ['staticMethodCall', 'string(foo)'],
]);

it('infers static method calls on child class', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['selfMethodCall', 'string(foo)'],
    ['staticMethodCall', 'string(bar)'],
    ['parentMethodCall', 'string(foo)'],
]);

it('infers static class fetch on parent', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['staticClassFetch', 'class-string<Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Foo>'],
]);

it('infers static class fetch on child', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(\Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['staticClassFetch', 'class-string<Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar>'],
]);

it('infers static class fetch on child when called from outside', function (string $method, string $expectedType) {
    $methodDef = $this->classAnalyzer
        ->analyze(CallRef_ReferenceTypeResolverTest::class)
        ->getMethodDefinition($method);
    expect($methodDef->getReturnType()->toString())->toBe($expectedType);
})->with([
    ['baz', 'class-string<Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar>'],
]);
class CallRef_ReferenceTypeResolverTest
{
    public static function baz()
    {
        return static::foo();
    }

    public static function foo()
    {
        return \Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::staticClassFetch();
    }
}

it('complex static call and property fetch', function () {
    $type = getStatementType('Dedoc\Scramble\Tests\Infer\Services\StaticCallsClasses\Bar::wow()');

    expect($type->toString())->toBe('string(foo)');
});

/*
 * Static method calls
 */
it('infers static method call type', function () {
    $type = analyzeFile(<<<'EOD'
<?php
class Foo {
    public static function foo ($a) {
        return $a;
    }
}
EOD)->getExpressionType("Foo::foo('wow')");

    expect($type->toString())->toBe('string(wow)');
});

it('infers static method call type with named args', function () {
    $type = analyzeFile(<<<'EOD'
<?php
class Foo {
    public static function foo ($a) {
        return $a;
    }
}
EOD)->getExpressionType("Foo::foo(a: 'wow')");

    expect($type->toString())->toBe('string(wow)');
});

it('infers static method call type with named unpacked args', function () {
    $type = analyzeFile(<<<'EOD'
<?php
class Foo {
    public static function foo ($a) {
        return $a;
    }
}
EOD)->getExpressionType("Foo::foo(...['a' => 'wow'])");

    expect($type->toString())->toBe('string(wow)');
});

/*
 * Ability to override accepted by type and track annotated types
 */
it('allows overriding types accepted by another type', function () {
    $functionType = new FunctionType(
        'wow',
        returnType: $expectedReturnType = new class('sample') extends ObjectType
        {
            public function acceptedBy(Type $otherType): bool
            {
                return $otherType instanceof StringType;
            }
        },
    );
    $functionType->setAttribute(
        'annotatedReturnType',
        new StringType,
    );

    $def = new FunctionLikeDefinition($functionType);

    FunctionLikeAstDefinitionBuilder::resolveFunctionParameterDefaults(
        new GlobalScope,
        $def,
    );

    FunctionLikeAstDefinitionBuilder::resolveFunctionReturnReferences(
        new GlobalScope,
        $def,
    );

    expect($actualReturnType = $functionType->getReturnType())
        ->toBeInstanceOf(ObjectType::class)
        ->and($actualReturnType->name)
        ->toBe($expectedReturnType->name);
});

it('resolves only arguments with templates referenced in return type', function () {
    $templates = [$t = new TemplateType('T')];
    $fn = tap(new FunctionType(
        '_',
        arguments: ['foo' => $t],
        returnType: new LiteralStringType('wow'),
    ), fn ($f) => $f->templates = $templates);

    expect(ReferenceTypeResolver::getInstance()->resolve(
        new GlobalScope,
        new CallableCallReferenceType($fn, [
            new class extends AbstractType implements LateResolvingType
            {
                public function resolve(): Type
                {
                    throw new LogicException('should not happen');
                }

                public function isResolvable(): bool
                {
                    return true;
                }

                public function isSame(Type $type)
                {
                    return false;
                }

                public function toString(): string
                {
                    return '__test__';
                }
            },
        ]),
    )->toString())->toBe('string(wow)');
});

it('resolves spread in union type', function () {
    $def = analyzeFile(<<<'EOD'
<?php
class JsonResourceExtensionTest_SpreadInMatch
{
    public function toArray(Request $request)
    {
        return match (mt_rand(0, 1)) {
            0 => [
                ...$this->typeA(),
                'type' => 'a',
            ],
            1 => [
                ...$this->typeB(),
                'type' => 'b',
            ],
        };
    }

    private function typeA(): array
    {
        return ['id' => 1, 'name' => 'Type A'];
    }

    private function typeB(): array
    {
        return ['id' => 2, 'name' => 'Type B'];
    }
}
EOD)->getClassDefinition('JsonResourceExtensionTest_SpreadInMatch');

    expect($def->getMethod('toArray')->getReturnType()->toString())
        ->toBe('array{id: int(1), name: string(Type A), type: string(a)}|array{id: int(2), name: string(Type B), type: string(b)}');
});
