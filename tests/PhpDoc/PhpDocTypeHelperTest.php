<?php

use Composer\InstalledVersions;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\EnumCaseType;
use Dedoc\Scramble\Support\Type\UnknownType;
use Dedoc\Scramble\Tests\Files\Status;

function getPhpTypeFromDoc_Copy(string $phpDoc)
{
    $docNode = PhpDoc::parse($phpDoc);
    $varNode = $docNode->getVarTagValues()[0];

    return PhpDocTypeHelper::toType($varNode->type);
}

it('parses php doc into type correctly', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var Foo */', 'Foo'],
    ['/** @var Foo<Bar, Baz> */', 'Foo<Bar, Baz>'],
]);

it('parses nullable types', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var ?string */', 'string|null'],
]);

it('resolves nullable enum types', function (string $phpDocType, string $expectedTypeString) {
    $docNode = PhpDoc::parse($phpDocType, FileNameResolver::createForFile(__FILE__));
    $varNode = $docNode->getVarTagValues()[0];

    expect(PhpDocTypeHelper::toType($varNode->type)->toString())
        ->toBe($expectedTypeString);
})->with([
    ['/** @var ?Status */', Status::class.'|null'],
]);

it('parses tuple', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var array{float, float} */', 'list{float, float}'],
]);

it('parses class-string', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var class-string<mixed> */', 'class-string<mixed>'],
]);

it('parses list', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var list<float> */', 'array<float>'],
]);

it('parses integers', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var int */', 'int'],
    ['/** @var integer */', 'int'],
    ['/** @var positive-int */', 'int<1, max>'],
    ['/** @var negative-int */', 'int<min, -1>'],
    ['/** @var non-positive-int */', 'int<min, 0>'],
    ['/** @var non-negative-int */', 'int<0, max>'],
    ['/** @var non-zero-int */', 'int'],
    ['/** @var int<10, 11> */', 'int<10, 11>'],
    ['/** @var int<10, max> */', 'int<10, max>'],
    ['/** @var int<min, 10> */', 'int<min, 10>'],
    ['/** @var int<max, 10> */', 'int'],
    ['/** @var int<10, min> */', 'int'],
    ['/** @var int<0x10, 0xFF> */', 'int<16, 255>'],
    ['/** @var int<-0b11, 0o17> */', 'int<-3, 15>'],
    ['/** @var 42 */', 'int(42)'],
    ['/** @var -42 */', 'int(-42)'],
    ['/** @var 9223372036854775807 */', 'int(9223372036854775807)'],
    ['/** @var 9223372036854775808 */', 'int'],
    ['/** @var -9223372036854775808 */', 'int(-9223372036854775808)'],
    ['/** @var -9223372036854775809 */', 'int'],
    ['/** @var 0x1F */', 'int(31)'],
    ['/** @var -0x1F */', 'int(-31)'],
    ['/** @var 0x7FFFFFFFFFFFFFFF */', 'int(9223372036854775807)'],
    ['/** @var 0x8000000000000000 */', 'int'],
    ['/** @var 0xFFFFFFFFFFFFFFFF */', 'int'],
    ['/** @var 0x000000008000000000000000 */', 'int'],
    ['/** @var -0x8000000000000000 */', 'int(-9223372036854775808)'],
    ['/** @var -0x8000000000000001 */', 'int'],
    ['/** @var 0b101 */', 'int(5)'],
    ['/** @var 0o17 */', 'int(15)'],
    ['/** @var 017 */', 'int(15)'],
    ['/** @var 0 */', 'int(0)'],
    ['/** @var 0x01|0x02 */', 'int(1)|int(2)'],
]);

it('parses integers with digit separators', function () {
    expect(getPhpTypeFromDoc_Copy('/** @var 1_000 */')->toString())->toBe('int(1000)');
})->skip(
    fn () => version_compare(InstalledVersions::getVersion('phpstan/phpdoc-parser') ?? '0', '1.21.0', '<'),
    'phpdoc-parser reads digit separators since 1.21.0',
);

it('parses strings', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ['/** @var string */', 'string'],
    ['/** @var non-empty-string */', 'string'],
    ['/** @var callable-string */', 'string'],
    ['/** @var numeric-string */', 'string'],
    ['/** @var non-falsy-string */', 'string'],
    ['/** @var truthy-string */', 'string'],
    ['/** @var literal-string */', 'string'],
    ['/** @var lowercase-string */', 'string'],
    ['/** @var uppercase-string */', 'string'],
    ['/** @var non-empty-lowercase-string */', 'string'],
    ['/** @var non-empty-uppercase-string */', 'string'],
    ['/** @var non-empty-literal-string */', 'string'],
]);

it('parses unions', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    ["/** @var 'idle'|'charging'|'discharging'|null */", 'string(idle)|string(charging)|string(discharging)|null'],
]);

it('normalizes legacy Collection|T[] phpdoc idiom', function (string $phpDocType, string $expectedTypeString) {
    expect(
        getPhpTypeFromDoc_Copy($phpDocType)->toString()
    )->toBe($expectedTypeString);
})->with([
    [
        '/** @var \Illuminate\Support\Collection|\App\Models\Event[] */',
        '\Illuminate\Support\Collection<int, \App\Models\Event>',
    ],
    [
        '/** @var \Illuminate\Database\Eloquent\Collection|\App\Models\Event[] */',
        '\Illuminate\Database\Eloquent\Collection<int, \App\Models\Event>',
    ],
    [
        '/** @var \Illuminate\Support\Collection|\App\Models\Event[]|null */',
        '\Illuminate\Support\Collection<int, \App\Models\Event>|null',
    ],
    [
        '/** @var \Illuminate\Support\Collection|array<\App\Models\Event> */',
        '\Illuminate\Support\Collection<int, \App\Models\Event>',
    ],
    // Already generic — leave alone
    [
        '/** @var \Illuminate\Support\Collection<int, \App\Models\Event>|\App\Models\Event[] */',
        '\Illuminate\Support\Collection<int, \App\Models\Event>|array<\App\Models\Event>',
    ],
    // Bare array without item type — leave alone
    [
        '/** @var \Illuminate\Support\Collection|array */',
        '\Illuminate\Support\Collection|array<mixed>',
    ],
    // Ambiguous: multiple collections — leave alone
    [
        '/** @var \Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection|\App\Models\Event[] */',
        '\Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection|array<\App\Models\Event>',
    ],
]);

function getResolvedPhpTypeFromDoc(string $phpDocType)
{
    $docNode = PhpDoc::parse("/** @var {$phpDocType} */", FileNameResolver::createForFile(__FILE__));

    return PhpDocTypeHelper::toType($docNode->getVarTagValues()[0]->type);
}

it('documents constants and enum cases by their values', function (string $phpDocType, array $expectedSchema) {
    $transformer = app()->make(TypeTransformer::class, [
        'context' => new OpenApiContext(new OpenApi('3.1.0'), new GeneratorConfig),
    ]);

    expect($transformer->transform(getResolvedPhpTypeFromDoc($phpDocType))->toArray())->toBe($expectedSchema);
})->with([
    'string constant' => ['PhpDocTypeHelperTest_Constants::MODE_A', ['type' => 'string', 'const' => 'a']],
    'integer constant' => ['PhpDocTypeHelperTest_Constants::LIMIT', ['type' => 'integer', 'const' => 10]],
    'fully qualified name' => ['\\PhpDocTypeHelperTest_Constants::LIMIT', ['type' => 'integer', 'const' => 10]],
    'constant holding an enum case' => ['PhpDocTypeHelperTest_Constants::STATUS', ['type' => 'string', 'const' => 'draft']],
    'prefix wildcard' => ['PhpDocTypeHelperTest_Constants::MODE_*', ['type' => 'string', 'enum' => ['a', 'b']]],
    'suffix wildcard' => ['PhpDocTypeHelperTest_Constants::*_A', ['type' => 'string', 'const' => 'a']],
    'imported enum case' => ['Status::DRAFT', ['type' => 'string', 'const' => 'draft']],
    'all enum cases' => ['Status::*', ['type' => 'string', 'enum' => ['draft', 'published', 'archived']]],
    'union of enum cases' => ['Status::DRAFT|Status::PUBLISHED', ['type' => 'string', 'enum' => ['draft', 'published']]],
    'nullable enum case' => ['?Status::DRAFT', ['type' => ['string', 'null'], 'enum' => ['draft', null]]],
    'nested in array shape' => ['array{status: Status::DRAFT}', [
        'type' => 'object',
        'properties' => ['status' => ['type' => 'string', 'const' => 'draft']],
        'required' => ['status'],
    ]],
]);

it('keeps enum case type when it is referenced in php doc', function () {
    expect(getResolvedPhpTypeFromDoc('Status::DRAFT'))
        ->toBeInstanceOf(EnumCaseType::class)
        ->toString()->toBe(Status::class.'::DRAFT');
});

it('parses constants without a scalar value', function (string $phpDocType, string $expectedTypeString) {
    expect(getResolvedPhpTypeFromDoc($phpDocType)->toString())->toBe($expectedTypeString);
})->with([
    ['PhpDocTypeHelperTest_Constants::OPTIONS', 'array{foo: string(bar)}'],
    ['PhpDocTypeHelperTest_PureEnum::One', 'PhpDocTypeHelperTest_PureEnum::One'],
    ['PhpDocTypeHelperTest_Constants::class', 'class-string<PhpDocTypeHelperTest_Constants>'],
]);

it('falls back to unknown type when constant cannot be resolved', function (string $phpDocType) {
    expect(getResolvedPhpTypeFromDoc($phpDocType))->toBeInstanceOf(UnknownType::class);
})->with([
    'MissingClass::A',
    'MissingClass::*',
    'PhpDocTypeHelperTest_Constants::MISSING',
    'PhpDocTypeHelperTest_Constants::MISSING_*',
    'self::MODE_A',
    'static::MODE_*',
]);

class PhpDocTypeHelperTest_Constants
{
    public const MODE_A = 'a';

    public const MODE_B = 'b';

    public const LIMIT = 10;

    public const STATUS = Status::DRAFT;

    public const OPTIONS = ['foo' => 'bar'];
}

enum PhpDocTypeHelperTest_PureEnum
{
    case One;
}
