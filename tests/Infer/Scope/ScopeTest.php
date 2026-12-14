<?php

function getStatementTypeForScopeTest(string $statement, array $extensions = [])
{
    return analyzeFile('<?php', $extensions)->getExpressionType($statement);
}

it('records the invocation of a first-class callable but skips its creation', function () {
    $definition = analyzeFile('<?php function callback() { $cb = strlen(...); $cb("abc"); }')
        ->getFunctionDefinition('callback');

    $calls = $definition->getScope()->getMethodCalls();

    expect($calls)->toHaveCount(1)
        ->and($calls[0]->name->name)->toBe('cb');
});

it('infers property fetch nodes types', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['$foo->bar', 'unknown'],
    ['$foo->bar->{"baz"}', 'unknown'],
]);

it('infers ternary expressions nodes types', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['unknown() ? 1 : null', 'int(1)|null'],
    ['unknown() ? 1 : 1', 'int(1)'],
    ['unknown() ?: 1', 'unknown|int(1)'],
    ['(int) unknown() ?: "w"', 'int|string(w)'],
    ['1 ?: 1', 'int(1)'],
    ['unknown() ? 1 : unknown()', 'int(1)|unknown'],
    ['unknown() ? unknown() : unknown()', 'unknown'],
    ['unknown() ?: unknown()', 'unknown'],
    ['unknown() ?: true ?: 1', 'unknown|boolean(true)|int(1)'],
    ['unknown() ?: unknown() ?: unknown()', 'unknown'],
]);

it('infers expressions from a null coalescing operator', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['unknown() ?? 1', 'unknown|int(1)'],
    ['(int) unknown() ?? "w"', 'int'],
    ['1 ?? 1', 'int(1)'],
    ['unknown() ?? unknown()', 'unknown'],
    ['unknown() ?? true ?? 1', 'unknown|boolean(true)'],
    ['unknown() ?? unknown() ?? unknown()', 'unknown'],
]);

it('removes null from the left side of a null coalescing operator', function ($code, $expectedTypeString) {
    expect(analyzeFile(<<<'PHP'
<?php
function nullableString(): ?string {}
function nullableInt(): ?int {}
function alwaysNull(): null {}
PHP)->getExpressionType($code)->toString())->toBe($expectedTypeString);
})->with([
    ['nullableString() ?? ""', 'string'],
    ['nullableInt() ?? 0', 'int'],
    ['alwaysNull() ?? "x"', 'string(x)'],
]);

it('infers match node type', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    [<<<'EOD'
match (unknown()) {
    42 => 1,
    default => null,
}
EOD, 'int(1)|null'],
]);

it('infers throw node type', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['throw new Exception("foo")', 'never'],
]);

it('infers var var type', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['$$a', 'unknown'],
]);

it('infers array type with const fetch keys', function ($code, $expectedTypeString) {
    expect(getStatementTypeForScopeTest($code)->toString())->toBe($expectedTypeString);
})->with([
    ['['.Foo_ScopeTest::class.'::FOO => 42]', 'array{foo: int(42)}'],
]);
class Foo_ScopeTest
{
    const FOO = 'foo';
}
