<?php

namespace Dedoc\Scramble;

use Closure;
use Dedoc\Scramble\Configuration\ApiPath;
use Dedoc\Scramble\Configuration\DocumentTransformers;
use Dedoc\Scramble\Configuration\JsonApiConfig;
use Dedoc\Scramble\Configuration\OperationTransformers;
use Dedoc\Scramble\Configuration\ParametersExtractors;
use Dedoc\Scramble\Configuration\RendererConfig;
use Dedoc\Scramble\Configuration\RuleTransformers;
use Dedoc\Scramble\Configuration\ServerVariables;
use Dedoc\Scramble\Contracts\AllRulesSchemasTransformer;
use Dedoc\Scramble\Contracts\RuleTransformer;
use Dedoc\Scramble\Contracts\SecurityDocumentationStrategy;
use Dedoc\Scramble\Enums\JsonApiArraySerialization;
use Dedoc\Scramble\Support\Generator\ServerVariable;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Utils;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;

class GeneratorConfig
{
    /** @var list<Tag> */
    public array $tags = [];

    public bool $createMissingParents = true;

    /**
     * @var (Closure(Router, mixed): Route)|string|null
     */
    public Closure|string|null $uiRoute = null;

    /**
     * @var (Closure(Router, mixed): Route)|string|null
     */
    public Closure|string|null $documentRoute = null;

    /**
     * @var Closure(Route): (string|string[])
     */
    public Closure $operationMethodsResolver;

    /**
     * Whether JsonResource schemas consider known eager-loaded Eloquent relations.
     */
    private bool $eagerLoadAnalysis = true;

    public function __construct(
        public readonly string $name = Scramble::DEFAULT_API,
        private array $config = [],
        private ?Closure $routeResolver = null,
        public readonly ParametersExtractors $parametersExtractors = new ParametersExtractors,
        public readonly OperationTransformers $operationTransformers = new OperationTransformers,
        public readonly DocumentTransformers $documentTransformers = new DocumentTransformers,
        public readonly RuleTransformers $ruleTransformers = new RuleTransformers,
        public readonly ServerVariables $serverVariables = new ServerVariables,
        ?Closure $operationMethodsResolver = null,
        public JsonApiConfig $jsonApi = new JsonApiConfig,
        private ?ApiPath $resolvedApiPath = null,
    ) {
        $this->operationMethodsResolver = $operationMethodsResolver ?: fn (Route $r) => $r->methods()[0];
    }

    public function config(array $config)
    {
        $this->config = $config;
        $this->resolvedApiPath = null;

        return $this;
    }

    public function routes(?Closure $routeResolver = null)
    {
        if (count(func_get_args()) === 0) {
            return $this->routeResolver ?: $this->defaultRoutesFilter(...);
        }

        if ($routeResolver) {
            $this->routeResolver = $routeResolver;
        }

        return $this;
    }

    public function routeResolver(): ?Closure
    {
        return $this->routeResolver;
    }

    public function renderer(): RendererConfig
    {
        $renderer = $this->get('renderer', 'elements');
        $defaults = RendererConfig::defaults()[$renderer] ?? ['view' => 'scramble::docs'];

        if ($renderer === 'elements' && Arr::has($this->config, 'ui.logo')) {
            $ui = $this->get('ui', []);

            return new RendererConfig(array_merge(
                $defaults,
                $this->get('renderers.elements', []),
                collect(is_array($ui) ? $ui : [])->mapWithKeys(fn ($v, $k) => [Str::camel($k) => $v])->all(),
            ));
        }

        return new RendererConfig(array_merge(
            $defaults,
            $this->get('renderers.'.$renderer, []),
        ));
    }

    /**
     * @param  (Closure(Router, mixed): Route)|string|false  $ui
     * @param  (Closure(Router, mixed): Route)|string|false  $document
     */
    public function expose(Closure|string|false $ui = false, Closure|string|false $document = false): static
    {
        if (count(func_get_args()) === 1 && isset(func_get_args()[0]) && func_get_args()[0] === false) {
            $this->uiRoute = null;
            $this->documentRoute = null;

            return $this;
        }

        $this->uiRoute = $ui ?: null;
        $this->documentRoute = $document ?: null;

        return $this;
    }

    private function defaultRoutesFilter(Route $route)
    {
        $expectedDomain = $this->get('api_domain');

        return $this->apiPath()->matches($route->uri)
            && (! $expectedDomain || $route->getDomain() === $expectedDomain);
    }

    public function apiPath(): ApiPath
    {
        return $this->resolvedApiPath ??= ApiPath::from($this->get('api_path'), 'api');
    }

    public function afterOpenApiGenerated(?callable $afterOpenApiGenerated = null)
    {
        if (count(func_get_args()) === 0) {
            return $this->documentTransformers->all();
        }

        if ($afterOpenApiGenerated) {
            $this->documentTransformers->append($afterOpenApiGenerated);
        }

        return $this;
    }

    public function useConfig(array $config): static
    {
        $this->config = $config;
        $this->resolvedApiPath = null;

        return $this;
    }

    public function cloneWithoutExposing(?string $name = null): self
    {
        $clone = new self(
            name: $name ?? $this->name,
            config: $this->config,
            routeResolver: $this->routeResolver,
            parametersExtractors: clone $this->parametersExtractors,
            operationTransformers: clone $this->operationTransformers,
            documentTransformers: clone $this->documentTransformers,
            ruleTransformers: clone $this->ruleTransformers,
            serverVariables: clone $this->serverVariables,
            operationMethodsResolver: $this->operationMethodsResolver,
            jsonApi: clone $this->jsonApi,
        );

        $clone->eagerLoadAnalysis = $this->eagerLoadAnalysis;
        $clone->tags = Utils::deepCopy($this->tags);
        $clone->createMissingParents = $this->createMissingParents;

        return $clone;
    }

    public function withoutEagerLoadAnalysis(): static
    {
        $this->eagerLoadAnalysis = false;

        return $this;
    }

    public function withEagerLoadAnalysis(): static
    {
        $this->eagerLoadAnalysis = true;

        return $this;
    }

    public function eagerLoadAnalysis(): bool
    {
        return $this->eagerLoadAnalysis;
    }

    public function withParametersExtractors(callable $callback): static
    {
        $callback($this->parametersExtractors);

        return $this;
    }

    public function withOperationTransformers(array|string|callable $cb): static
    {
        if ($this->isOperationTransformerMapper($cb)) {
            $cb($this->operationTransformers);

            return $this;
        }

        $this->operationTransformers->append($cb);

        return $this;
    }

    /**
     * @param  list<class-string<RuleTransformer|AllRulesSchemasTransformer>>|class-string<RuleTransformer|AllRulesSchemasTransformer>|(callable(RuleTransformers): void)  $cb
     */
    public function withRuleTransformers(array|string|callable $cb): self
    {
        if (is_callable($cb)) {
            $cb($this->ruleTransformers);

            return $this;
        }

        $this->ruleTransformers->append($cb);

        return $this;
    }

    private function isOperationTransformerMapper($cb): bool
    {
        if (! $cb instanceof Closure) {
            return false;
        }

        $reflection = new ReflectionFunction($cb);

        return count($reflection->getParameters()) === 1
            && $reflection->getParameters()[0]->getType() instanceof ReflectionNamedType
            && is_a($reflection->getParameters()[0]->getType()->getName(), OperationTransformers::class, true);
    }

    public function withDocumentTransformers(array|string|callable $cb): static
    {
        if ($this->isDocumentTransformerMapper($cb)) {
            $cb($this->documentTransformers);

            return $this;
        }

        $this->documentTransformers->append($cb);

        return $this;
    }

    private function isDocumentTransformerMapper($cb): bool
    {
        if (! $cb instanceof Closure) {
            return false;
        }

        $reflection = new ReflectionFunction($cb);

        return count($reflection->getParameters()) === 1
            && $reflection->getParameters()[0]->getType() instanceof ReflectionNamedType
            && is_a($reflection->getParameters()[0]->getType()->getName(), DocumentTransformers::class, true);
    }

    /**
     * Defines document tags, replacing any previously configured tags.
     * Explicit metadata takes precedence over metadata inferred from groups.
     *
     * A tag may name a parent that no tag declares. By default the parent is
     * added as a bare tag, so the document stays valid. With
     * `createMissingParents: false` generation fails instead, so every parent
     * has to be declared here, with its description.
     *
     * @param  list<Tag>  $tags
     */
    public function withTags(array $tags, bool $createMissingParents = true): static
    {
        $this->tags = $tags;
        $this->createMissingParents = $createMissingParents;

        return $this;
    }

    public function openApiVersion(): OpenApiVersion
    {
        return $this->get('openapi_version', OpenApiVersion::V3_1);
    }

    /**
     * @param  (callable(ServerVariables): void)|array<string, ServerVariable>  $variables
     */
    public function withServerVariables(callable|array $variables)
    {
        if (is_callable($variables)) {
            $variables($this->serverVariables);

            return $this;
        }

        $this->serverVariables->use($variables);

        return $this;
    }

    /**
     * Force Scramble to use `PATCH` for `PUT|PATCH` routes.
     */
    public function preferPatchMethod(): static
    {
        return $this->resolveOperationMethodsUsing(function (Route $route): string {
            $methods = array_map('strtolower', $route->methods());

            return in_array('patch', $methods) && in_array('put', $methods) ? 'patch' : $methods[0];
        });
    }

    /**
     * @param  Closure(Route): (string|string[])  $resolver
     */
    public function resolveOperationMethodsUsing(Closure $resolver): static
    {
        $this->operationMethodsResolver = $resolver;

        return $this;
    }

    public function jsonApi(
        JsonApiArraySerialization $arraySerialization = JsonApiArraySerialization::Comma,
        ?int $maxRelationshipDepth = null,
    ): static {
        $this->jsonApi = new JsonApiConfig(
            arraySerialization: $arraySerialization,
            maxRelationshipDepth: $maxRelationshipDepth,
        );

        return $this;
    }

    public function get(string $key, mixed $default = null)
    {
        return Arr::get($this->config, $key, $default);
    }

    public function securityStrategy(): ?SecurityDocumentationStrategy
    {
        $value = $this->get('security_strategy');

        if ($value === null) {
            return null;
        }

        [$class, $options] = is_string($value)
            ? [$value, []]
            : (is_array($value) && count($value) === 2 && is_string($value[0])
                ? [$value[0], $value[1]]
                : [null, []]);

        if ($class === null) {
            throw new InvalidArgumentException(
                'Invalid scramble.security_strategy config. Expected null, a class-string, or [class-string, options array].'
            );
        }

        $strategy = app($class, is_array($options) ? $options : []);

        if (! $strategy instanceof SecurityDocumentationStrategy) {
            throw new InvalidArgumentException(
                "Security strategy [{$class}] must implement ".SecurityDocumentationStrategy::class.'.'
            );
        }

        return $strategy;
    }
}
