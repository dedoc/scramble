<?php

use Dedoc\Scramble\Tests\Support\Type\Files\NativeBooleanLiteralTypes;
use Illuminate\Routing\Route;

test('response()->noContent() call support', function () {
    \Illuminate\Support\Facades\Route::get('api/test', [Foo_Test::class, 'index']);

    \Dedoc\Scramble\Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument);
});
class Foo_Test
{
    public function index()
    {
        return response()->noContent();
    }
}

test('response()->json() call support with phpdoc help', function () {
    \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestTwo::class, 'index']);

    \Dedoc\Scramble\Scramble::routes(fn (Route $r) => $r->uri === 'api/test');
    $openApiDocument = app()->make(\Dedoc\Scramble\Generator::class)();

    assertMatchesSnapshot($openApiDocument);
});
class Foo_TestTwo
{
    public function index()
    {
        return response()->json([
            /** @var array{msg: string, code: int} */
            'error' => $var,
        ], 500);
    }
}

test('multiple responses support', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestThree::class, 'index']));

    assertMatchesSnapshot($openApiDocument);
});
class Foo_TestThree
{
    public function index()
    {
        try {
            something_some();
        } catch (\Throwable $e) {
            return response()->json([
                /** @var array{msg: string, code: int} */
                'error' => $var,
            ], 500);
        }
        if ($foo) {
            return response()->json(['foo' => 'one']);
        }

        return response()->json(['foo' => 'bar']);
    }
}

test('manually annotated responses resources support', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestFive::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'data' => ['$ref' => '#/components/schemas/Foo_TestFiveResource'],
            ],
            'required' => ['data'],
        ]);
});
class Foo_TestFive
{
    public function index()
    {
        /**
         * @body Foo_TestFiveResource
         */
        return response()->json(['foo' => 'bar']);
    }
}
class Foo_TestFiveResource extends \Illuminate\Http\Resources\Json\JsonResource
{
    public static $wrap = 'data';

    public function toArray(\Illuminate\Http\Request $request)
    {
        return [
            'foo' => $this->id,
        ];
    }
}

test('automated response status code inference when using ->response->setStatusCode method', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestSix::class, 'single']));

    expect($openApiDocument['paths']['/test']['get']['responses'][201]['content']['application/json']['schema'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'data' => [
                    '$ref' => '#/components/schemas/Foo_TestFiveResource',
                ],
            ],
            'required' => ['data'],
        ]);
});

test('automated response status code inference when using collection ->response->setStatusCode method', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestSix::class, 'collection']));

    expect($openApiDocument['paths']['/test']['get']['responses'][201]['content']['application/json']['schema'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/Foo_TestFiveResource'],
                ],
            ],
            'required' => [
                0 => 'data',
            ],
        ]);
});
class Foo_TestSix
{
    public function single()
    {
        return (new Foo_TestFiveResource)->response()->setStatusCode(201);
    }

    public function collection()
    {
        return Foo_TestFiveResource::collection()->response()->setStatusCode(201);
    }
}

test('does not wrap resources when resource is wrapped', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_TestSeven::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])
        ->toBe(['$ref' => '#/components/schemas/Foo_TestSevenResource']);
    expect($openApiDocument['components']['schemas']['Foo_TestSevenResource'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'data' => [
                    'type' => 'object',
                    'properties' => ['foo' => ['type' => 'string']],
                    'required' => ['foo'],
                ],
            ],
            'required' => ['data'],
            'title' => 'Foo_TestSevenResource',
        ]);
});
class Foo_TestSevenResource extends \Illuminate\Http\Resources\Json\JsonResource
{
    public static $wrap = 'data';

    public function toArray(\Illuminate\Http\Request $request)
    {
        return [
            'data' => [
                'foo' => $this->id,
            ],
        ];
    }
}
class Foo_TestSeven
{
    public function index()
    {
        return new Foo_TestSevenResource(unknown());
    }
}

test('does not wrap resources when resource is passed to json response explicitly', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', Foo_TestEight::class));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])
        ->toBe(['$ref' => '#/components/schemas/Foo_TestEightResource']);
    expect($openApiDocument['components']['schemas']['Foo_TestEightResource'])
        ->toBe([
            'type' => 'object',
            'properties' => ['foo' => ['type' => 'string']],
            'required' => ['foo'],
            'title' => 'Foo_TestEightResource',
        ]);
});

class Foo_TestEightResource extends \Illuminate\Http\Resources\Json\JsonResource
{
    public static $wrap = 'data';

    public function toArray(\Illuminate\Http\Request $request)
    {
        return [
            'foo' => $this->id,
        ];
    }
}
class Foo_TestEight
{
    public function __invoke()
    {
        return response()->json(new Foo_TestEightResource(unknown()));
    }
}

test('documents boolean literal values with const', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', [Foo_BooleanLiteralValuesController::class, 'index']));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'ok' => ['type' => 'boolean', 'const' => true],
                'a' => ['type' => 'integer', 'const' => 1],
            ],
            'required' => ['ok', 'a'],
        ]);
});
class Foo_BooleanLiteralValuesController
{
    public function index()
    {
        return ['ok' => true, 'a' => 1];
    }
}

test('documents native boolean literal property types with const', function () {
    $openApiDocument = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', Foo_BooleanLiteralPropertiesController::class));

    expect($openApiDocument['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'])
        ->toBe(['$ref' => '#/components/schemas/NativeBooleanLiteralTypes'])
        ->and($openApiDocument['components']['schemas']['NativeBooleanLiteralTypes'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'true' => ['type' => 'boolean', 'const' => true],
                'false' => ['type' => 'boolean', 'const' => false],
            ],
            'required' => ['true', 'false'],
            'title' => 'NativeBooleanLiteralTypes',
        ]);
})->skip(PHP_VERSION_ID < 80200, 'Standalone true and false types require PHP 8.2');
class Foo_BooleanLiteralPropertiesController
{
    public function __invoke()
    {
        return new NativeBooleanLiteralTypes;
    }
}

test('preserves boolean discriminators in PHPDoc array shape unions', function () {
    $document = generateForRoute(fn () => \Illuminate\Support\Facades\Route::get('api/test', Foo_RetryPolicyController::class));
    $schema = $document['paths']['/test']['get']['responses'][200]['content']['application/json']['schema'];

    expect($schema['anyOf'][0]['properties']['retry'])->toBe(['type' => 'boolean', 'const' => true])
        ->and($schema['anyOf'][0]['required'])->toBe(['retry', 'max_attempts', 'delay_seconds'])
        ->and($schema['anyOf'][1]['properties']['retry'])->toBe(['type' => 'boolean', 'const' => false]);
});
class Foo_RetryPolicyController
{
    /**
     * @return array{retry: true, max_attempts: int, delay_seconds: int}|array{retry: false}
     */
    public function __invoke(): array
    {
        return unknown();
    }
}
