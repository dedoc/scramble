<?php

namespace Dedoc\Scramble\Support\RuleTransforming;

use Dedoc\Scramble\Diagnostics\DiagnosticsCollector;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\ContainerUtils;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Illuminate\Support\Collection;

class RuleTransformerContext
{
    /**
     * @param  Collection<int, Rule>  $fieldRules
     */
    public function __construct(
        public string $field,
        public Collection $fieldRules,
        public OpenApi $openApi,
        public GeneratorConfig $config,
        public DiagnosticsCollector $diagnostics = new DiagnosticsCollector,
    ) {}

    /**
     * @param  array{field?: string, fieldRules?: Collection<int, Rule>}  $bindings
     */
    public static function makeFromOpenApiContext(OpenApiContext $openApiContext, array $bindings = []): self
    {
        return ContainerUtils::makeContextable(RuleTransformerContext::class, [
            OpenApi::class => $openApiContext->openApi,
            GeneratorConfig::class => $openApiContext->config,
            DiagnosticsCollector::class => $openApiContext->diagnostics,
            ...$bindings,
        ]);
    }
}
