<?php

use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('encodes sequential numeric property names as a JSON object', function (string $method) {
    $type = (new ObjectType)
        ->addProperty('0', new StringType)
        ->addProperty('1', new IntegerType);

    expect(json_encode($type->{$method}()['properties']))
        ->toBe('{"0":{"type":"string"},"1":{"type":"integer"}}');
})->with(['serializeAs31', 'serializeAs32']);

it('keeps properties as an array when names are not sequential numbers', function (array $names) {
    $type = new ObjectType;

    foreach ($names as $name) {
        $type->addProperty($name, new StringType);
    }

    expect($type->toArray()['properties'])->toBeArray()->toHaveKeys($names);
})->with([
    'words' => [['a', 'b']],
    'numbers not starting from zero' => [['1', '2']],
    'mixed' => [['0', 'a']],
]);

it('documents validation rules with numeric keys as an object', function () {
    $openApiDocument = generateForRoute(
        fn () => Route::post('api/test', NumericPropertyNamesTest_Controller::class),
    );

    $schema = $openApiDocument['paths']['/test']['post']['requestBody']['content']['application/json']['schema'];

    expect(json_encode($schema['properties']['answers']))->toBe(json_encode([
        'type' => 'object',
        'properties' => (object) [
            '0' => ['type' => 'string'],
            '1' => ['type' => 'integer'],
        ],
        'required' => ['0', '1'],
    ]));
});

class NumericPropertyNamesTest_Controller
{
    public function __invoke(Request $request)
    {
        $request->validate([
            'answers.0' => 'required|string',
            'answers.1' => 'required|integer',
        ]);
    }
}
