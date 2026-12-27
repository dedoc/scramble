<?php

use Dedoc\Scramble\Infer\Definition\ClassDefinition;
use Dedoc\Scramble\Infer\Definition\ClassPropertyDefinition;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Infer\Extensions\ExtensionsBroker;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\TemplateTypesSolver;
use Dedoc\Scramble\Infer\Services\TypeOperations;
use Dedoc\Scramble\Infer\UnresolvableArgumentTypeBag;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\FunctionType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Union;

beforeEach(function () {
    $this->analysis = analyzeFile(<<<'PHP'
<?php
class Box {
    private string $value;

    public function __construct(string $value) {
        $this->value = $value;
    }

    public function get(): string {
        return $this->value;
    }
}

class Identity {
    public function same($item) {
        return $item;
    }
}

class Consumer {
    public function read(Box $box) {
        return $box->get();
    }

    public function forward(string $value) {
        return (new Identity)->same($value);
    }

    public function construct(string $value) {
        return (new Box($value))->get();
    }

    public function unknown($value) {
        return (new Identity)->same($value);
    }
}
PHP);
});

it('uses declared property bounds for class templates on a plain object receiver', function () {
    $box = $this->analysis->getClassDefinition('Box');
    $propertyTemplate = $box->properties['value']->type;

    // Consumer::read receives a plain Box, without inferred constructor arguments.
    // Its property template must already have a concrete mapping before get() is resolved.
    $templates = (new TemplateTypesSolver)->getClassContextTemplates(new ObjectType('Box'), $box);

    expect($templates[$propertyTemplate->name] ?? null)->toBeInstanceOf(StringType::class);
});

it('recursively unwraps template bounds in union receivers before calling methods', function () {
    $index = new Index;
    foreach (['FirstReceiver' => new IntegerType, 'SecondReceiver' => new StringType, 'ThirdReceiver' => new BooleanType] as $name => $returnType) {
        $method = new FunctionLikeDefinition(new FunctionType('value', returnType: $returnType), definingClassName: $name);
        $method->isFullyAnalyzed = true;

        $index->registerClassDefinition(new ClassDefinition($name, methods: [
            'value' => $method,
        ]));
    }
    $receiver = new Union([
        new TemplateType('TOuter', new Union([
            new ObjectType('FirstReceiver'),
            new TemplateType('TInner', new ObjectType('SecondReceiver')),
        ])),
        new ObjectType('ThirdReceiver'),
    ]);

    $result = (new TypeOperations($index, new ExtensionsBroker([])))
        ->callMethod($receiver, 'value', new UnresolvableArgumentTypeBag([]));

    expect($result->toString())->toBe('int|string|boolean');
});

// Box<U>->wow must be U when Box is Box<T> wow is T
it('preserves the argument template when fetching a generic property', function () {
    $index = new Index;
    $propertyTemplate = new TemplateType('T');
    $argumentTemplate = new TemplateType('U', new StringType);
    $index->registerClassDefinition(new ClassDefinition(
        'Box',
        templateTypes: [$propertyTemplate],
        properties: ['wow' => new ClassPropertyDefinition($propertyTemplate)],
    ));

    $result = (new TypeOperations($index, new ExtensionsBroker([])))
        ->fetchProperty(new Generic('Box', [$argumentTemplate]), 'wow');

    expect($result)->toBeInstanceOf(TemplateType::class)
        ->and($result->name)->toBe($argumentTemplate->name);
});

it('normalizes unbounded templates to mixed before invoking the distribution callback', function () {
    $operations = new TypeOperations(new Index, new ExtensionsBroker([]));
    $distribute = new ReflectionMethod(TypeOperations::class, 'distribute');

    $result = $distribute->invoke($operations, new TemplateType('T'), fn ($receiver) => $receiver);

    expect($result)->toBeInstanceOf(MixedType::class);
});

it('preserves the caller parameter template through a method call', function (string $methodName, bool $bounded) {
    $method = $this->analysis->getClassDefinition('Consumer')->getMethodDefinition($methodName);
    $parameter = $method->type->arguments['value'];
    $returnType = $method->getReturnType();

    expect($returnType)->toBeInstanceOf(TemplateType::class)
        ->and($returnType->name)->toBe($parameter->name)
        ->and($returnType->is?->toString())->toBe($bounded ? 'string' : null);
})->with([
    'typed parameter forwarded to another method' => ['forward', true],
    'typed parameter forwarded through a constructor and getter' => ['construct', true],
    'untyped parameter forwarded to another method' => ['unknown', false],
]);

// wrap() returns Envelope<array{name: TName}> and stores Bar on $this. Self-out belongs on
// the receiver, so the envelope payload must stay the array.
it('does not apply self-out to a generic return that is not the receiver', function () {
    $foo = Foo_SelfOutEnvelopeTypeOperationsTest::class;
    $envelope = Envelope_SelfOutEnvelopeTypeOperationsTest::class;

    analyzeClass($foo);

    $result = (new TypeOperations(app(Index::class), new ExtensionsBroker([])))
        ->callMethod(new ObjectType($foo), 'wrap', new UnresolvableArgumentTypeBag([]));

    expect($result->toString())->toBe($envelope.'<array{name: TName}>');
});

class Bar_SelfOutEnvelopeTypeOperationsTest
{
    public function __construct(public string $name) {}
}

/** @template T */
class Envelope_SelfOutEnvelopeTypeOperationsTest
{
    public function __construct(public mixed $payload) {}
}

class Foo_SelfOutEnvelopeTypeOperationsTest
{
    private ?Bar_SelfOutEnvelopeTypeOperationsTest $cached = null;

    public function remember(): Bar_SelfOutEnvelopeTypeOperationsTest
    {
        $this->cached = new Bar_SelfOutEnvelopeTypeOperationsTest('ok');

        return $this->cached;
    }

    public function wrap(): Envelope_SelfOutEnvelopeTypeOperationsTest
    {
        $bar = $this->remember();

        return new Envelope_SelfOutEnvelopeTypeOperationsTest(['name' => $bar->name]);
    }
}
