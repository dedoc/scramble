<?php

namespace Dedoc\Scramble\Tests\Support\TypeToSchemaExtensions;

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Tests\Files\SampleCircleModel;
use Dedoc\Scramble\Tests\Files\SamplePostModel;
use Dedoc\Scramble\Tests\Files\SampleUserModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

if (! class_exists(JsonApiResource::class)) {
    test('JSON:API resources are available')->skip('JSON:API resources are not available in this Laravel version.');

    return;
}

beforeEach(function () {
    $this->context = new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig);
    $this->infer = app(Infer::class);
    $this->transformer = app()->make(TypeTransformer::class, [
        'context' => $this->context,
    ]);
});

test('to schema', function () {
    $type = getStatementType(JsonApiResourceTypeToSchemaTest_Resource::class.'::make()');

    $this->transformer->transform($type);

    expect($this->transformer->getComponents()->getSchema('JsonApiResourceTypeToSchemaTest_Resource')->toArray())->toBe([
        'type' => 'object',
        'properties' => [
            'id' => [
                'type' => 'string',
            ],
            'type' => [
                'type' => 'string',
                'const' => 'json_api_resource_type_to_schema_test_',
            ],
            'attributes' => [
                'type' => 'object',
                'properties' => [
                    'name' => [
                        'type' => 'string',
                    ],
                    'email' => [
                        'type' => 'string',
                    ],
                    'created_at' => [
                        'type' => ['string', 'null'],
                        'format' => 'date-time',
                    ],
                ],
            ],
        ],
        'required' => [
            'id',
            'type',
        ],
    ]);
});
/**
 * @property-read SampleUserModel $resource
 */
class JsonApiResourceTypeToSchemaTest_Resource extends JsonApiResource
{
    public $attributes = [
        'name',
        'email',
        'created_at',
    ];
}

test('toId PHPDoc documents resource and relationship identifiers', function (string $resourceClass) {
    $type = getStatementType($resourceClass.'::make()');

    $this->transformer->transform($type);

    $schema = $this->transformer->getComponents()->getSchema(class_basename($resourceClass))->toArray();
    $id = $schema['properties']['id'];

    expect($id)
        ->toMatchArray([
            'type' => 'string',
            'description' => 'The prefixed identifier. Use the replacement identifier instead.',
            'examples' => ['spec_01a24b4d0d7a78249860e7a9b2721e6b', '123'],
            'format' => 'prefixed-id',
            'default' => 'spec_default',
            'deprecated' => true,
        ])
        ->and($schema['properties']['relationships']['properties']['parent']['properties']['data']['properties']['id'])
        ->toBe($id);
})->with([
    'without a model' => JsonApiResourceTypeToSchemaTest_AnnotatedIdResource::class,
    'inherited annotations override the model UUID format' => JsonApiResourceTypeToSchemaTest_InheritedIdResource::class,
]);

class JsonApiResourceTypeToSchemaTest_AnnotatedIdResource extends JsonApiResource
{
    public $relationships = [
        'parent' => JsonApiResourceTypeToSchemaTest_AnnotatedIdResource::class,
    ];

    /**
     * The prefixed identifier.
     *
     * @example spec_01a24b4d0d7a78249860e7a9b2721e6b
     * @example 123
     *
     * @format prefixed-id
     *
     * @default spec_default
     *
     * @deprecated Use the replacement identifier instead.
     */
    public function toId(Request $request): string
    {
        return $this->prefixed_id;
    }
}

/**
 * @property-read JsonApiResourceTypeToSchemaTest_UuidModel $resource
 */
class JsonApiResourceTypeToSchemaTest_InheritedIdResource extends JsonApiResourceTypeToSchemaTest_AnnotatedIdResource {}

class JsonApiResourceTypeToSchemaTest_UuidModel extends SampleUserModel
{
    use HasUuids;
}

test('to response with jsonapi object when jsonApiInformation is set', function () {
    JsonApiResource::configure(
        version: '1.1',
    );

    $type = getStatementType(JsonApiResourceTypeToSchemaTest_ResourceWithJsonApiInfo::class.'::make()');

    $response = $this->transformer->toResponse($type);

    expect($response->toArray()['content']['application/vnd.api+json']['schema']['properties']['jsonapi'])->toBe([
        'type' => 'object',
        'properties' => [
            'version' => [
                'type' => 'string',
                'const' => '1.1',
            ],
        ],
        'required' => ['version'],
    ]);
})->after(fn () => JsonApiResourceTypeToSchemaTest_ResourceWithJsonApiInfo::$jsonApiInformation = []);

test('to response without jsonapi object when jsonApiInformation is empty', function () {
    $type = getStatementType(JsonApiResourceTypeToSchemaTest_Resource::class.'::make()');

    $response = $this->transformer->toResponse($type);

    expect($response->toArray()['content']['application/vnd.api+json']['schema']['properties'])->not->toHaveKey('jsonapi');
});

test('to response with deep includes', function () {
    $type = getStatementType(JsonApiResourceTypeToSchemaTest_PostResource::class.'::make()');

    $response = $this->transformer->toResponse($type);

    expect($response->toArray()['content']['application/vnd.api+json']['schema']['properties']['included'])->toBe([
        'type' => 'array',
        'items' => [
            'anyOf' => [
                [
                    '$ref' => '#/components/schemas/JsonApiResourceTypeToSchemaTest_UserResource',
                ],
                [
                    '$ref' => '#/components/schemas/JsonApiResourceTypeToSchemaTest_CircleResource',
                ],
            ],
        ],
    ]);
});
/**
 * @property-read SamplePostModel $resource
 */
class JsonApiResourceTypeToSchemaTest_PostResource extends JsonApiResource
{
    public $attributes = [
        'created_at',
    ];

    public $relationships = [
        'user' => JsonApiResourceTypeToSchemaTest_UserResource::class,
    ];
}
/**
 * @property-read SampleUserModel $resource
 */
class JsonApiResourceTypeToSchemaTest_UserResource extends JsonApiResource
{
    public $attributes = [
        'name',
    ];

    public $relationships = [
        'circles' => JsonApiResourceTypeToSchemaTest_CircleResource::class,
    ];
}
/**
 * @property-read SampleCircleModel $resource
 */
class JsonApiResourceTypeToSchemaTest_CircleResource extends JsonApiResource
{
    public $attributes = [
        'some_int',
    ];
}
/**
 * @property-read SampleUserModel $resource
 */
class JsonApiResourceTypeToSchemaTest_ResourceWithJsonApiInfo extends JsonApiResource
{
    public $attributes = [
        'name',
    ];
}
