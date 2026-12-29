<?php

it('does not apply self-out to a generic return that is not the receiver', function () {
    $foo = Foo_SelfOutReturnTypeTest::class;
    $envelope = Envelope_SelfOutReturnTypeTest::class;

    expect(getStatementType("(new {$foo})->wrap()")->toString())
        ->toBe($envelope.'<array{name: string}>');
});

class Bar_SelfOutReturnTypeTest
{
    public function __construct(public string $name) {}
}

/** @template T */
class Envelope_SelfOutReturnTypeTest
{
    public function __construct(public mixed $payload) {}
}

class Foo_SelfOutReturnTypeTest
{
    private ?Bar_SelfOutReturnTypeTest $cached = null;

    public function remember(): Bar_SelfOutReturnTypeTest
    {
        $this->cached = new Bar_SelfOutReturnTypeTest('ok');

        return $this->cached;
    }

    public function wrap(): Envelope_SelfOutReturnTypeTest
    {
        $bar = $this->remember();

        return new Envelope_SelfOutReturnTypeTest(['name' => $bar->name]);
    }
}
