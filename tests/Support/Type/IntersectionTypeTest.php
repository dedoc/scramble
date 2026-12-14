<?php

namespace Dedoc\Scramble\Tests\Support\Type;

use Dedoc\Scramble\Support\Type\IntersectionType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\TypeHelper;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Tests\TestUtils;

it('checks equality between intersection types', function (IntersectionType $a, IntersectionType $b, bool $expected) {
    expect($a->isSame($b))->toBe($expected);
})->with([
    'identical intersections' => [
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B')]),
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B')]),
        true,
    ],
    'shorter prefix against longer' => [
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B')]),
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B'), new ObjectType('C')]),
        false,
    ],
    'longer against shorter prefix' => [
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B'), new ObjectType('C')]),
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B')]),
        false,
    ],
    'different member at same length' => [
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('B')]),
        fn () => new IntersectionType([new ObjectType('A'), new ObjectType('C')]),
        false,
    ],
    'same members with non-sequential array keys' => [
        fn () => new IntersectionType([1 => new ObjectType('A'), 3 => new ObjectType('B')]),
        fn () => new IntersectionType([0 => new ObjectType('A'), 1 => new ObjectType('B')]),
        true,
    ],
]);

it('returns false when comparing intersection type against non-intersection type', function () {
    $intersection = new IntersectionType([new ObjectType('A'), new ObjectType('B')]);

    expect($intersection->isSame(new ObjectType('A')))->toBeFalse();
});

it('preserves distinct intersections of different lengths in unions and merges', function (string $first, string $second) {
    $a = TestUtils::parseType($first);
    $b = TestUtils::parseType($second);

    $wrapped = Union::wrap([$a, $b]);
    expect($wrapped)->toBeInstanceOf(Union::class);
    expect($wrapped->types)->toHaveCount(2);

    $merged = TypeHelper::mergeTypes($a, $b);
    expect($merged)->toBeInstanceOf(Union::class);
    expect($merged->types)->toHaveCount(2);
})->with([
    'shorter first' => ['A&B', 'A&B&C'],
    'longer first' => ['A&B&C', 'A&B'],
]);

it('handles nullable DNF union of intersections with different lengths in withoutNull', function () {
    $dnf = TestUtils::parseType('(A&B)|(A&B&C)|null');

    $nonNull = TypeHelper::withoutNull($dnf);

    expect($nonNull)->toBeInstanceOf(Union::class);
    expect($nonNull->types)->toHaveCount(2);
    expect($nonNull->toString())->toBe('A&B|A&B&C');
});
