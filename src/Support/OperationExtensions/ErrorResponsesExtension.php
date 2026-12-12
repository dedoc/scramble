<?php

namespace Dedoc\Scramble\Support\OperationExtensions;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Infer\Definition\FunctionLikeDefinition;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Literal\LiteralBooleanType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\TemplateType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * This extension is responsible for adding exceptions to the method return type
 * that may happen when an app navigates to the route.
 */
class ErrorResponsesExtension extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo)
    {
        if (! $definition = $routeInfo->getActionDefinition()) {
            return;
        }

        $this->attachNotFoundException($operation, $definition);
        $this->attachAuthorizationException($routeInfo, $definition);
        $this->attachAuthenticationException($routeInfo, $definition);
        $this->attachThrottleException($routeInfo, $definition);
        $this->attachCustomRequestExceptions($definition);
    }

    private function attachNotFoundException(Operation $operation, FunctionLikeDefinition $definition)
    {
        $hasModelParams = collect($operation->parameters)
            ->contains(function (Parameter $parameter) {
                return $parameter->in === 'path'
                    && $parameter->schema->type->getAttribute('isModelId') === true;
            });

        if (! $hasModelParams) {
            return;
        }

        $definition->type->exceptions[] = new ObjectType(ModelNotFoundException::class);
    }

    private function attachAuthorizationException(RouteInfo $routeInfo, FunctionLikeDefinition $definition)
    {
        if (! collect($routeInfo->route->gatherMiddleware())->contains(fn ($m) => is_string($m) && Str::startsWith($m, ['can:', Authorize::class.':']))) {
            return;
        }

        if (collect($definition->getExceptionTypes())->contains(fn (Type $e) => $e->isInstanceOf(AuthorizationException::class))) {
            return;
        }

        $definition->type->exceptions[] = new ObjectType(AuthorizationException::class);
    }

    private function attachAuthenticationException(RouteInfo $routeInfo, FunctionLikeDefinition $definition)
    {
        if (count($routeInfo->phpDoc()->getTagsByName('@unauthenticated'))) {
            return;
        }

        $isAuthMiddleware = fn ($m) => is_string($m) && (in_array($m, ['auth', Authenticate::class]) || Str::startsWith($m, ['auth:', Authenticate::class.':']));

        if (! collect($routeInfo->route->gatherMiddleware())->contains($isAuthMiddleware)) {
            return;
        }

        if (collect($definition->getExceptionTypes())->contains(fn (Type $e) => $e->isInstanceOf(AuthenticationException::class))) {
            return;
        }

        $definition->type->exceptions[] = new ObjectType(AuthenticationException::class);
    }

    private function attachThrottleException(RouteInfo $routeInfo, FunctionLikeDefinition $definition)
    {
        $isThrottleMiddleware = fn ($m) => is_string($m) && (in_array($m, ['throttle', ThrottleRequests::class]) || Str::startsWith($m, ['throttle:', ThrottleRequests::class.':']));

        if (! collect($routeInfo->route->gatherMiddleware())->contains($isThrottleMiddleware)) {
            return;
        }

        if (collect($definition->getExceptionTypes())->contains(fn (Type $e) => $e->isInstanceOf(ThrottleRequestsException::class))) {
            return;
        }

        $definition->type->exceptions[] = new ObjectType(ThrottleRequestsException::class);
    }

    private function attachCustomRequestExceptions(FunctionLikeDefinition $definition)
    {
        if (! $formRequest = collect($definition->type->arguments)->first(fn (Type $arg) => $arg->isInstanceOf(FormRequest::class))) {
            return;
        }

        $formRequest = $formRequest instanceof ObjectType
            ? $formRequest
            : ($formRequest instanceof TemplateType ? $formRequest->is : null);

        if (! $formRequest) {
            return;
        }

        $formRequest = $this->infer->analyzeClass($formRequest->name);

        if (
            $formRequest->hasMethodDefinition('rules')
            || $formRequest->hasMethodDefinition('after')
        ) {
            $definition->type->exceptions[] = new ObjectType(ValidationException::class);
        }

        if ($formRequest->hasMethodDefinition('authorize')) {
            $authorizeReturnType = $formRequest->getMethodCallType('authorize');
            if (
                (! $authorizeReturnType instanceof LiteralBooleanType)
                || $authorizeReturnType->value !== true
            ) {
                $definition->type->exceptions[] = new ObjectType(AuthorizationException::class);
            }
        }
    }
}
