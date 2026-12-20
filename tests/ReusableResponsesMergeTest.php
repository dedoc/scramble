<?php

use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types as OpenApiTypes;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

beforeEach(function () {
    Scramble::registerExtension(SameStatusReferencesExtension::class);
});

it('merges reusable responses with the same status code', function () {
    $openApiDocument = generateForRoute(
        fn () => RouteFacade::get('api/test', [SameStatusReferencesController::class, 'both'])
    );

    $responses = $openApiDocument['paths']['/test']['get']['responses'];

    expect(array_keys($responses))->toBe([200, 409])
        ->and($responses[409])->toBe([
            'description' => "Conflict first\n\nConflict second",
            'content' => [
                'application/json' => [
                    'schema' => [
                        'anyOf' => [
                            [
                                'type' => 'object',
                                'properties' => ['first' => ['type' => 'string']],
                            ],
                            [
                                'type' => 'object',
                                'properties' => ['second' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
            ],
        ])
        ->and($openApiDocument['components']['responses'] ?? [])->not->toHaveKeys([
            'SameStatusFirstException',
            'SameStatusSecondException',
        ]);
});

it('keeps a single reusable response as a reference', function () {
    $openApiDocument = generateForRoute(
        fn () => RouteFacade::get('api/test', [SameStatusReferencesController::class, 'single'])
    );

    expect($openApiDocument['paths']['/test']['get']['responses'][409])->toBe([
        '$ref' => '#/components/responses/SameStatusFirstException',
    ])->and($openApiDocument['components']['responses']['SameStatusFirstException'])
        ->toHaveKey('description', 'Conflict first');
});

it('preserves reference order when merging non-adjacent same-status responses', function () {
    $openApiDocument = generateForRoute(
        fn () => RouteFacade::get('api/test', [SameStatusReferencesController::class, 'ordered'])
    );

    expect(array_keys($openApiDocument['paths']['/test']['get']['responses']))->toBe([200, 409, 404])
        ->and($openApiDocument['paths']['/test']['get']['responses'][409]['description'])->toBe("Conflict first\n\nConflict second")
        ->and($openApiDocument['paths']['/test']['get']['responses'][404])->toBe([
            '$ref' => '#/components/responses/SameStatusOtherException',
        ])
        ->and($openApiDocument['components']['responses'])->toHaveKey('SameStatusOtherException')
        ->not->toHaveKeys(['SameStatusFirstException', 'SameStatusSecondException']);
});

it('does not duplicate a repeated reusable response', function () {
    $openApiDocument = generateForRoute(
        fn () => RouteFacade::get('api/test', [SameStatusReferencesController::class, 'repeated'])
    );

    expect($openApiDocument['paths']['/test']['get']['responses'][409])->toBe([
        '$ref' => '#/components/responses/SameStatusFirstException',
    ])->and($openApiDocument['components']['responses'])->toHaveKey('SameStatusFirstException');
});

class SameStatusFirstException extends Exception {}

class SameStatusSecondException extends Exception {}

class SameStatusOtherException extends Exception {}

class SameStatusReferencesController
{
    /**
     * @throws SameStatusFirstException|SameStatusSecondException
     */
    public function both(): void {}

    /**
     * @throws SameStatusFirstException
     */
    public function single(): void {}

    /**
     * @throws SameStatusFirstException|SameStatusOtherException|SameStatusSecondException
     */
    public function ordered(): void {}

    /**
     * @throws SameStatusFirstException|SameStatusFirstException
     */
    public function repeated(): void {}
}

class SameStatusReferencesExtension extends ExceptionToResponseExtension
{
    private const RESPONSES = [
        SameStatusFirstException::class => [409, 'first', 'Conflict first'],
        SameStatusSecondException::class => [409, 'second', 'Conflict second'],
        SameStatusOtherException::class => [404, 'other', 'Not found other'],
    ];

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && array_key_exists($type->name, self::RESPONSES);
    }

    public function toResponse(Type $type): Response
    {
        [$code, $property, $description] = self::RESPONSES[$type->name];

        return Response::make($code)
            ->setDescription($description)
            ->setContent(
                'application/json',
                Schema::fromType((new OpenApiTypes\ObjectType)->addProperty($property, new OpenApiTypes\StringType)),
            );
    }

    public function reference(ObjectType $type): Reference
    {
        return new Reference('responses', Str::start($type->name, '\\'), $this->components);
    }
}
