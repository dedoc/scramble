<?php

use Dedoc\Scramble\Infer\Definition\ClassDefinition;
use Dedoc\Scramble\Infer\Extensions\ExtensionsBroker;
use Dedoc\Scramble\Infer\Scope\Index;
use Dedoc\Scramble\Infer\Services\TypeOperations;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\SelfType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Union;

beforeEach(function () {
    $this->index = new Index;
    $this->index->registerClassDefinition(new ClassDefinition('Box', templateTypes: [
        new TemplateType('TValue', new StringType),
        new TemplateType('TOther'),
    ]));
    $this->operations = new TypeOperations($this->index, new ExtensionsBroker([]));
});

it('specializes plain receivers with bounds and mixed for unbounded templates', function () {
    $receiver = (new ObjectType('Box'))->withAssignedPropertyType('value', new StringType);
    $receiver->setAttribute('source', 'receiver');

    $result = $this->operations->normalizeReceiver($receiver);

    expect($result)->toBeInstanceOf(Generic::class)
        ->and($result->toString())->toBe('Box<string, mixed>')
        ->and($result->propertyTypes)->toBe($receiver->propertyTypes)
        ->and($result->getAttribute('source'))->toBe('receiver');
});

it('preserves explicit generic arguments and self receivers', function () {
    $argument = new TemplateType('TValue', new StringType);
    $generic = new Generic('Box', [$argument]);
    $self = new SelfType('Box');

    expect($this->operations->normalizeReceiver($generic))->toBe($generic)
        ->and($this->operations->normalizeReceiver($self))->toBe($self);
});

it('normalizes template bounds and union members', function () {
    $receiver = new TemplateType('TOuter', new Union([
        new TemplateType('TInner', new ObjectType('Box')),
        new ObjectType('UnknownReceiver'),
    ]));

    expect($this->operations->normalizeReceiver($receiver)->toString())->toBe('Box<string, mixed>|UnknownReceiver');
});

it('fetches properties from every branch of a union containing a union bound', function () {
    $receiver = new Union([
        new TemplateType('T', new Union([
            (new ObjectType('A'))->withAssignedPropertyType('value', new StringType),
            (new ObjectType('B'))->withAssignedPropertyType('value', new IntegerType),
        ])),
        (new ObjectType('C'))->withAssignedPropertyType('value', new BooleanType),
    ]);

    expect($this->operations->fetchProperty($receiver, 'value')->toString())->toBe('string|int|boolean');
});

it('keeps attributes of a collapsed union off the original member', function () {
    $member = new StringType;
    $receiver = new Union([$member, new TemplateType('T', new StringType)]);
    $receiver->setAttribute('source', 'union');

    $result = $this->operations->normalizeReceiver($receiver);

    expect($result)->toBeInstanceOf(StringType::class)
        ->and($result->getAttribute('source'))->toBe('union')
        ->and($member->hasAttribute('source'))->toBeFalse();
});

it('does not recursively expand object bounds', function () {
    $this->index->registerClassDefinition(new ClassDefinition('Node', templateTypes: [
        new TemplateType('TNext', new ObjectType('Node')),
    ]));

    expect($this->operations->normalizeReceiver(new ObjectType('Node'))->toString())->toBe('Node<Node>');
});
