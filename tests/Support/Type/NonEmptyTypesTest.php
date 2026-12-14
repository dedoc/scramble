<?php

use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\GenericClassStringType;
use Dedoc\Scramble\Support\Type\IntegerRangeType;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\MixedType;
use Dedoc\Scramble\Support\Type\NeverType;
use Dedoc\Scramble\Support\Type\NonEmptyArrayType;
use Dedoc\Scramble\Support\Type\NonEmptyStringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Union;

it('checks NonEmptyStringType acceptance semantics', function () {
    $nonEmptyString = new NonEmptyStringType;
    $string = new StringType;

    expect($nonEmptyString->accepts(new NonEmptyStringType))->toBeTrue()
        ->and($nonEmptyString->accepts(new LiteralStringType('foo')))->toBeTrue()
        ->and($nonEmptyString->accepts(new LiteralStringType('0')))->toBeTrue()
        ->and($nonEmptyString->accepts(new GenericClassStringType(new ObjectType(stdClass::class))))->toBeTrue()
        ->and($nonEmptyString->accepts(new LiteralStringType('')))->toBeFalse()
        ->and($nonEmptyString->accepts($string))->toBeFalse()
        ->and($string->accepts($nonEmptyString))->toBeTrue();
});

it('checks NonEmptyArrayType acceptance and intersection semantics', function () {
    $bareNonEmpty = new NonEmptyArrayType;
    $nonEmptyInts = new NonEmptyArrayType(new IntegerType);
    $nonEmptyStrings = new NonEmptyArrayType(new StringType);
    $nonEmptyMap = new NonEmptyArrayType(new IntegerType, new StringType);

    expect($bareNonEmpty->accepts(new NonEmptyArrayType))->toBeTrue()
        ->and($bareNonEmpty->accepts($nonEmptyMap))->toBeTrue()
        ->and($bareNonEmpty->accepts(new ArrayType))->toBeFalse()
        ->and($bareNonEmpty->accepts(new StringType))->toBeFalse()
        ->and($bareNonEmpty->accepts(new KeyedArrayType([])))->toBeFalse()
        ->and($bareNonEmpty->accepts(new KeyedArrayType([
            new ArrayItemType_('a', new IntegerType, isOptional: true),
        ])))->toBeFalse()
        ->and($bareNonEmpty->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new ArrayType(new IntegerType), shouldUnpack: true),
        ])))->toBeFalse()
        ->and($bareNonEmpty->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new NonEmptyArrayType(new IntegerType), shouldUnpack: true),
        ])))->toBeTrue()
        ->and($bareNonEmpty->accepts(new KeyedArrayType([
            new ArrayItemType_('a', new IntegerType),
        ])))->toBeTrue();

    expect($nonEmptyInts->accepts(new NonEmptyArrayType(new IntegerType)))->toBeTrue()
        ->and($nonEmptyInts->accepts(new ArrayType(new IntegerType)))->toBeFalse()
        ->and($nonEmptyInts->accepts($nonEmptyStrings))->toBeFalse()
        ->and($nonEmptyInts->accepts($nonEmptyMap))->toBeFalse()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
        ])))->toBeTrue()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
            new ArrayItemType_(null, new ArrayType(new IntegerType), shouldUnpack: true),
        ])))->toBeTrue()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
            new ArrayItemType_(null, new ArrayType(new StringType), shouldUnpack: true),
        ])))->toBeFalse()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new NonEmptyArrayType(new IntegerType), shouldUnpack: true),
        ])))->toBeTrue()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new NonEmptyArrayType(new StringType), shouldUnpack: true),
        ])))->toBeFalse()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_('name', new IntegerType),
        ])))->toBeFalse()
        ->and($nonEmptyInts->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new StringType),
        ])))->toBeFalse()
        ->and($nonEmptyMap->accepts(new KeyedArrayType([
            new ArrayItemType_('count', new IntegerType),
        ])))->toBeTrue()
        ->and($nonEmptyInts->intersect($nonEmptyStrings))->toBeInstanceOf(NeverType::class);
});

it('checks ArrayType key constraints, unpacked spreads, and unsealed shapes', function () {
    $intRangeKeyed = new ArrayType(new MixedType, new IntegerRangeType(1, 10));
    $arrayKeyMap = new ArrayType(new IntegerType, new Union([new IntegerType, new StringType]));
    $nonEmptyKeyMap = new NonEmptyArrayType(new IntegerType, new NonEmptyStringType);
    $intsArray = new ArrayType(new IntegerType);

    expect($intRangeKeyed->accepts(new ArrayType(new MixedType, new StringType)))->toBeFalse()
        ->and($intRangeKeyed->accepts(new ArrayType(new MixedType, new IntegerRangeType(2, 5))))->toBeTrue()
        ->and($intRangeKeyed->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new StringType),
        ])))->toBeFalse()
        ->and($intRangeKeyed->accepts(new KeyedArrayType([
            new ArrayItemType_(1, new StringType),
        ])))->toBeTrue()
        ->and($arrayKeyMap->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
            new ArrayItemType_('a', new IntegerType),
        ])))->toBeTrue()
        ->and($nonEmptyKeyMap->accepts(new KeyedArrayType([
            new ArrayItemType_('foo', new IntegerType),
        ])))->toBeTrue()
        ->and($nonEmptyKeyMap->accepts(new KeyedArrayType([
            new ArrayItemType_('', new IntegerType),
        ])))->toBeFalse()
        ->and($nonEmptyKeyMap->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new IntegerType, keyType: new NonEmptyStringType),
        ])))->toBeTrue()
        ->and($nonEmptyKeyMap->accepts(new KeyedArrayType([
            new ArrayItemType_(null, new IntegerType, keyType: new StringType),
        ])))->toBeFalse()
        ->and($intsArray->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
        ], unsealed: new ArrayType(new IntegerType))))->toBeTrue()
        ->and($intsArray->accepts(new KeyedArrayType([
            new ArrayItemType_(0, new IntegerType),
        ], unsealed: new ArrayType(new StringType))))->toBeFalse()
        ->and($intsArray->accepts(new StringType))->toBeFalse();
});
