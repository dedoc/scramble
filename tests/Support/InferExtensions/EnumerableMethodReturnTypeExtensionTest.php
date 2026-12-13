<?php

use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Tests\Files\SamplePostModel;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\LazyCollection;

it('infers items of array returned from `toArray`', function (string $expression, string $expectedTypeString) {
    expect(getStatementType($expression)->toString())->toBe($expectedTypeString);
})->with([
    'array shape' => ['collect([1, 2])->map(fn (int $i) => ["id" => $i])->toArray()', 'array<array{id: int}>'],
    'after another method' => ['collect([1, 2])->map(fn (int $i) => ["id" => $i])->values()->toArray()', 'array<array{id: int}>'],
    'scalars' => ['collect([1, "a", null])->toArray()', 'array<int(1)|string(a)|null>'],
    'keys' => ['collect(["a" => 1])->toArray()', 'array<string(a), int(1)>'],
    'nested collection' => ['collect([collect([1])])->toArray()', 'array<array<int(1)>>'],
    'objects that are not arrayable' => ['collect([new \DateTime])->toArray()', 'array<DateTime>'],
    'lazy collection' => ['\\'.LazyCollection::class.'::make([1])->toArray()', 'array<int(1)>'],
]);

it('keeps unknown items as mixed', function (string $expression) {
    $type = getStatementType($expression);

    expect($type)->toBeInstanceOf(ArrayType::class)
        ->and($type->value)->toBeInstanceOf(MixedType::class);
})->with([
    'collect($unknown)->toArray()',
    'collect()->toArray()',
]);

it('converts models to arrays in `toArray`', function () {
    $modelType = getStatementType('(new '.SamplePostModel::class.')->toArray()')->toString();

    expect(getStatementType(SamplePostModel::class.'::all()->toArray()')->toString())
        ->toBe("array<$modelType>")
        ->and(getStatementType('(new '.SamplePostModel::class.')->children')->toString())
        ->toBe(EloquentCollection::class.'<int, '.SamplePostModel::class.'>')
        ->and(getStatementType('(new '.SamplePostModel::class.')->children->toArray()')->toString())
        ->toBe("array<$modelType>");
});

it('documents items of mapped collection converted to array in resource', function () {
    $openApiDocument = generateForRoute(fn () => Route::get('api/test', [Controller_EnumerableMethodReturnTypeExtensionTest::class, 'show']));

    $expectedSchema = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
            ],
            'required' => ['id', 'title'],
        ],
    ];

    expect($openApiDocument['components']['schemas']['Resource_EnumerableMethodReturnTypeExtensionTest']['properties'])->toBe([
        'children' => $expectedSchema,
        'children_from_method' => $expectedSchema,
    ]);
});

class Controller_EnumerableMethodReturnTypeExtensionTest
{
    public function show()
    {
        return new Resource_EnumerableMethodReturnTypeExtensionTest(new SamplePostModel);
    }
}

/**
 * @mixin SamplePostModel
 */
class Resource_EnumerableMethodReturnTypeExtensionTest extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'children' => $this->children->map(function (SamplePostModel $child) {
                return ['id' => $child->id, 'title' => $child->title];
            })->toArray(),
            'children_from_method' => $this->children(),
        ];
    }

    private function children(): array
    {
        return $this->children->map(function (SamplePostModel $child) {
            return ['id' => $child->id, 'title' => $child->title];
        })->toArray();
    }
}
