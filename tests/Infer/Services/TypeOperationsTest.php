<?php

use Dedoc\Scramble\Infer\Services\TemplateTypesSolver;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;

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
