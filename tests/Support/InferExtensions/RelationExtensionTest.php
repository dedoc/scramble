<?php

namespace Dedoc\Scramble\Tests\Support\InferExtensions;

use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\Services\ReferenceTypeResolver;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\Reference\PropertyFetchReferenceType;
use Dedoc\Scramble\Support\Type\TypeWalker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlainPostModel_RelationExtensionTest extends \Illuminate\Database\Eloquent\Model
{
    public function scopePublished(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }
}

class PlainUserModel_RelationExtensionTest extends \Illuminate\Database\Eloquent\Model
{
    public function posts()
    {
        return $this->hasMany(PlainPostModel_RelationExtensionTest::class);
    }
}

class CustomBuilder_RelationExtensionTest extends Builder
{
    public function notArchived(): self
    {
        return $this->whereNull($this->qualifyColumn('archived_at'));
    }
}

class CustomBuilderPostModel_RelationExtensionTest extends Model
{
    public function newEloquentBuilder($query): CustomBuilder_RelationExtensionTest
    {
        return new CustomBuilder_RelationExtensionTest($query);
    }
}

class CustomBuilderUserModel_RelationExtensionTest extends Model
{
    public function posts(): HasMany
    {
        return $this->hasMany(CustomBuilderPostModel_RelationExtensionTest::class);
    }
}

it('tracks relations passed to with() on relation', function (string $expression, string $expectedRelationsType) {
    $relationType = getStatementType($expression);

    expect($relationType)->toBeInstanceOf(Generic::class)
        ->and($relationType->name)->toBe(HasMany::class);

    $relationsType = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope,
            new PropertyFetchReferenceType($relationType->templateTypes[0], 'relations'),
        );

    expect($relationsType->toString())->toBe($expectedRelationsType);
})->with([
    'variadic strings' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments')->with('team')",
        'list{string(author), string(comments), string(team)}',
    ],
    'relation with closure' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', fn (\$q) => \$q)",
        'list{string(author)}',
    ],
    'array relations' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with(['author' => fn (\$q) => \$q, 'comments' => fn (\$q) => \$q])",
        'list{string(author), string(comments)}',
    ],
    'without variadic strings' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments', 'team')->without('author', 'comments')",
        'list{string(team)}',
    ],
    'withOnly replaces eager loads' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments')->withOnly('team')",
        'list{string(team)}',
    ],
    'setEagerLoads replaces eager loads' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author')->setEagerLoads(['comments', 'team'])",
        'list{string(comments), string(team)}',
    ],
    'withoutEagerLoads clears eager loads' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments')->withoutEagerLoads()",
        'list{}',
    ],
])->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('carries loaded relations from relation through get()', function (string $expression, string $expectedRelationsType) {
    $type = getStatementType($expression);

    $modelType = (new TypeWalker)->first(
        $type,
        fn ($t) => $t->isInstanceOf(PlainPostModel_RelationExtensionTest::class),
    );

    expect($modelType)->not->toBeNull();

    $relationsType = ReferenceTypeResolver::getInstance()
        ->resolve(
            new GlobalScope,
            new PropertyFetchReferenceType($modelType, 'relations'),
        );

    expect($relationsType->toString())->toBe($expectedRelationsType);
})->with([
    'get' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments')->get()",
        'list{string(author), string(comments)}',
    ],
    'first' => [
        PlainUserModel_RelationExtensionTest::class."::query()->first()->posts()->with('author', 'comments')->first()",
        'list{string(author), string(comments)}',
    ],
])->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('tracks relations after with() on assigned relation', function (string $mutatingExpression, string $expectedLoadedRelationsType) {
    $class = PlainUserModel_RelationExtensionTest::class;

    $type = getVariableTypeAfter(<<<PHP
\$user = {$class}::query()->first();
\$relation = \$user->posts();
{$mutatingExpression};
PHP,
        'relation',
    );

    expect($type->toString())
        ->toBe('Illuminate\Database\Eloquent\Relations\HasMany<'.PlainPostModel_RelationExtensionTest::class.', '.$class.'>')
        ->and($type->templateTypes[0]->getPropertyType('relations')->toString())
        ->toBe($expectedLoadedRelationsType);
})->with([
    'with' => [
        "\$relation->with('author')",
        'list{string(author)}',
    ],
    'sequential with calls' => [
        "\$relation->with('author')->with('comments')",
        'list{string(author), string(comments)}',
    ],
])->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('tracks loaded relations after a custom builder method forwarded through a relation', function () {
    $type = getStatementType(
        CustomBuilderUserModel_RelationExtensionTest::class
        ."::query()->first()->posts()->notArchived()->with(['author', 'comments'])->get()"
    );

    $modelType = (new TypeWalker)->first(
        $type,
        fn ($t) => $t->isInstanceOf(CustomBuilderPostModel_RelationExtensionTest::class),
    );

    expect($modelType)->not->toBeNull()
        ->and($modelType->getPropertyType('relations')->toString())
        ->toBe('list{string(author), string(comments)}');
})->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));

it('forwards scope call through relation', function () {
    $type = getStatementType(
        PlainUserModel_RelationExtensionTest::class
        .'::query()->first()->posts()->published()'
    );

    expect($type->toString())->toBe(
        HasMany::class.'<'.PlainPostModel_RelationExtensionTest::class.', '.PlainUserModel_RelationExtensionTest::class.'>'
    );
})->skip(fn () => ! version_compare(app()->version(), '11.15.0', '>='));
