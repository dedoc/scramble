<?php

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Tests\Files\Status;
use Illuminate\Support\Facades\Route;

function objectShapeType(string $phpDocType)
{
    $docNode = PhpDoc::parse("/** @var {$phpDocType} */", FileNameResolver::createForFile(__FILE__));

    return PhpDocTypeHelper::toType($docNode->getVarTagValues()[0]->type);
}

function objectShapeSchema(string $phpDocType): array
{
    $transformer = app()->make(TypeTransformer::class, [
        'context' => new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig),
    ]);

    return $transformer->transform(objectShapeType($phpDocType))->toArray();
}

it('documents object shapes as objects', function (string $phpDocType, array $expectedSchema) {
    expect(json_encode(objectShapeSchema($phpDocType)))->toBe(json_encode($expectedSchema));
})->with([
    'required and optional properties' => ['object{a: int, b?: string}', [
        'type' => 'object',
        'properties' => [
            'a' => ['type' => 'integer'],
            'b' => ['type' => 'string'],
        ],
        'required' => ['a'],
    ]],
    'quoted property names' => ["object{'first-name': string}", [
        'type' => 'object',
        'properties' => ['first-name' => ['type' => 'string']],
        'required' => ['first-name'],
    ]],
    'nested shapes' => ['object{a: object{b: int}, c: array{d: bool}}', [
        'type' => 'object',
        'properties' => [
            'a' => [
                'type' => 'object',
                'properties' => ['b' => ['type' => 'integer']],
                'required' => ['b'],
            ],
            'c' => [
                'type' => 'object',
                'properties' => ['d' => ['type' => 'boolean']],
                'required' => ['d'],
            ],
        ],
        'required' => ['a', 'c'],
    ]],
    'numeric property names' => ["object{'10': int, '20': string}", [
        'type' => 'object',
        'properties' => [
            '10' => ['type' => 'integer'],
            '20' => ['type' => 'string'],
        ],
        'required' => ['10', '20'],
    ]],
    'no properties' => ['object{}', ['type' => 'object']],
]);

it('resolves class names inside object shapes', function () {
    expect(objectShapeType('object{status: Status}')->getItemValueTypeByKey('status')->toString())
        ->toBe(Status::class);
});

it('documents object shape returned from a controller', function () {
    $openApiDocument = generateForRoute(fn () => Route::get('api/test', [ObjectShapeTest_Controller::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])->toBe([
        'type' => 'object',
        'properties' => [
            'a' => ['type' => 'integer'],
            'b' => ['type' => 'string'],
        ],
        'required' => ['a'],
    ]);
});

class ObjectShapeTest_Controller
{
    /**
     * @return object{a: int, b?: string}
     */
    public function index()
    {
        return $this->load();
    }

    private function load()
    {
        return json_decode('{"a": 1}');
    }
}
