<?php

namespace Dedoc\Scramble\Tests\Support\TypeToSchemaExtensions;

use Dedoc\Scramble\Attributes\Hidden;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\TypeToSchemaExtensions\PlainObjectToSchema;
use Dedoc\Scramble\Tests\Support\TypeToSchemaExtensions\Files\PlainObjectNativeBooleanLiterals;
use JsonSerializable;

beforeEach(function () {
    $this->components = new Components;
    $this->context = new OpenApiContext((new OpenApi('3.1.0'))->setComponents($this->components), new GeneratorConfig);
    $this->transformer = new TypeTransformer(app(Infer::class), $this->context, [
        PlainObjectToSchema::class,
    ]);
});

it('does not document stdClass as components schema', function () {
    $extension = new PlainObjectToSchema(
        app(Infer::class),
        $this->transformer,
        $this->components,
    );

    $type = new ObjectType(\stdClass::class);

    expect($extension->shouldHandle($type))->toBeFalse()
        ->and($extension->reference($type))->toBeNull();

    $schema = $this->transformer->transform($type);

    expect($schema->toArray())->not->toHaveKey('$ref')
        ->and($this->components->hasSchema('stdClass'))->toBeFalse();
});

it('handles plain object types', function () {
    $extension = new PlainObjectToSchema(
        app(Infer::class),
        $this->transformer,
        $this->components,
    );

    expect($extension->shouldHandle(new ObjectType(PlainObjectToSchemaTest_User::class)))->toBeTrue();
});

it('transforms plain object public properties to schema', function () {
    $schema = $this->transformer->transform(new ObjectType(PlainObjectToSchemaTest_User::class));

    expect($schema->toArray())
        ->toBe(['$ref' => '#/components/schemas/PlainObjectToSchemaTest_User'])
        ->and($this->components->getSchema('PlainObjectToSchemaTest_User')->toArray())
        ->toBe([
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                ],
                'name' => [
                    'type' => 'string',
                ],
            ],
            'required' => ['id', 'name'],
        ]);
});

class PlainObjectToSchemaTest_User
{
    public int $id = 42;

    public string $name = 'Jane';

    protected string $secret = 'hidden';
}

it('transforms json serializable plain object to schema', function () {
    $schema = $this->transformer->transform(new ObjectType(PlainObjectToSchemaTest_Profile::class));

    expect($schema->toArray())
        ->toBe(['$ref' => '#/components/schemas/PlainObjectToSchemaTest_Profile'])
        ->and($this->components->getSchema('PlainObjectToSchemaTest_Profile')->toArray())
        ->toBe([
            'type' => 'object',
            'properties' => [
                'email' => [
                    'type' => 'string',
                    'const' => 'a@b.c',
                ],
            ],
            'required' => ['email'],
        ]);
});

class PlainObjectToSchemaTest_Profile implements JsonSerializable
{
    public function jsonSerialize(): array
    {
        return [
            'email' => 'a@b.c',
        ];
    }
}

it('respects property PHPDoc and Hidden attribute', function () {
    $schema = $this->transformer->transform(new ObjectType(PlainObjectToSchemaTest_DocumentedUser::class));

    expect($schema->toArray())
        ->toBe(['$ref' => '#/components/schemas/PlainObjectToSchemaTest_DocumentedUser'])
        ->and($this->components->getSchema('PlainObjectToSchemaTest_DocumentedUser')->toArray())
        ->toBe([
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'The user display name.',
                ],
                'email' => [
                    'type' => 'string',
                ],
            ],
            'required' => ['name', 'email'],
        ]);
});

class PlainObjectToSchemaTest_DocumentedUser
{
    /** The user display name. */
    public string $name = 'Jane';

    #[Hidden]
    public string $secret = 'hidden';

    /**
     * @hidden
     */
    public string $token = 'token';

    public string $email = 'a@b.c';
}

it('transforms false union property types to boolean schemas', function () {
    $schema = $this->transformer->transform(new ObjectType(PlainObjectToSchemaTest_FalseUnion::class));

    expect($schema->toArray())
        ->toBe(['$ref' => '#/components/schemas/PlainObjectToSchemaTest_FalseUnion'])
        ->and($this->components->getSchema('PlainObjectToSchemaTest_FalseUnion')->toArray())
        ->toBe([
            'type' => 'object',
            'properties' => [
                'maybe' => [
                    'type' => ['string', 'boolean'],
                ],
            ],
            'required' => ['maybe'],
        ]);
});

class PlainObjectToSchemaTest_FalseUnion
{
    public string|false $maybe = 'x';
}

it('transforms standalone native true and false property types to boolean schemas', function () {
    require_once __DIR__.'/Files/PlainObjectNativeBooleanLiterals.php';

    $schema = $this->transformer->transform(new ObjectType(PlainObjectNativeBooleanLiterals::class));

    expect($schema->toArray())
        ->toBe(['$ref' => '#/components/schemas/PlainObjectNativeBooleanLiterals'])
        ->and($this->components->getSchema('PlainObjectNativeBooleanLiterals')->toArray())
        ->toBe([
            'type' => 'object',
            'properties' => [
                'ok' => [
                    'type' => 'boolean',
                ],
                'no' => [
                    'type' => 'boolean',
                ],
                'maybe' => [
                    'type' => ['string', 'boolean'],
                ],
            ],
            'required' => ['ok', 'no', 'maybe'],
        ]);
})->skip(PHP_VERSION_ID < 80200, 'Standalone true and false types require PHP 8.2');
