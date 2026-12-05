<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\OAuth;

use Cboxdk\StatamicMcp\Actions\ActionEffect;
use Cboxdk\StatamicMcp\Actions\CapabilityRegistry;
use Cboxdk\StatamicMcp\Auth\ScopeAvailability;
use Cboxdk\StatamicMcp\Auth\TokenScope;
use Cboxdk\StatamicMcp\Mcp\ExtraTools;
use Cboxdk\StatamicMcp\Mcp\Prompts\ContentWorkflowPrompt;
use Cboxdk\StatamicMcp\Mcp\Servers\StatamicMcpServer;
use Cboxdk\StatamicMcp\Mcp\Tools\BaseRouter;
use Illuminate\Http\Request;

/** Transport challenges describe the whole request before any handler writes. */
final class ScopeChallenge
{
    /** @return list<string> */
    public static function initialScopes(): array
    {
        // Every scope a grant can carry, so a client that requests what the
        // challenge or the resource metadata names (MCP's scope selection)
        // is offered all of it at consent. Consent still preselects only
        // oauth.default_scopes and leaves delete and admin unticked; `*` is
        // left out because requesting it preselects everything the user has.
        return array_values(array_filter(app(ScopeAvailability::class)->advertised(),
            fn (string $scope): bool => $scope !== TokenScope::FullAccess->value
                && (bool) config('statamic.mcp.tools.' . explode(':', $scope)[0] . '.enabled', true)));
    }

    /** @return list<string> */
    public function forRequest(Request $request): array
    {
        // Match HttpTransport's raw JSON parsing, including clients that send
        // JSON with a non-JSON Content-Type. Query parameters are not MCP calls.
        $envelope = json_decode($request->getContent(), true);
        if (! is_array($envelope) || ! is_array($envelope['params'] ?? null)) {
            return [];
        }
        $params = $envelope['params'];
        if (($envelope['method'] ?? '') === 'resources/read') {
            $uri = $params['uri'] ?? null;

            if (! is_string($uri) || ! str_starts_with($uri, 'statamic://')) {
                return [];
            }

            return match (explode('/', substr($uri, strlen('statamic://')))[0]) {
                'blueprints', 'fieldtypes' => ['blueprints:read'],
                'collections', 'taxonomies', 'sites' => ['structures:read'],
                'entries' => ['entries:read'],
                'forms' => ['forms:read'],
                default => [],
            };
        }
        if (($envelope['method'] ?? '') === 'prompts/get' && in_array($params['name'] ?? null, ContentWorkflowPrompt::NAMES, true)) {
            return (is_array($params['arguments'] ?? null) && isset($params['arguments']['id'])) || in_array($params['name'], ['translate_entry', 'edit_page_builder'], true)
                ? ['blueprints:read', 'entries:read'] : ['blueprints:read'];
        }
        if (($envelope['method'] ?? '') !== 'tools/call') {
            return [];
        }
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (! is_string($name) || ! is_array($arguments)) {
            return [];
        }
        $calls = [['name' => $name, 'arguments' => $arguments]];
        if ($name === 'execute_tools' && config('statamic.mcp.catalog.searchable', false)) {
            $calls = $arguments['calls'] ?? null;
            if (! is_array($calls) || ! array_is_list($calls) || count($calls) > max(1, config()->integer('mcp.tool_search.max_tool_calls', 25))) {
                return [];
            }
        }
        $required = [];
        $tools = null;
        foreach ($calls as $call) {
            if (! is_array($call) || ! is_string($call['name'] ?? null) || ! is_array($call['arguments'] ?? [])) {
                return []; // Malformed calls remain the protocol validator's job.
            }
            $args = array_filter($call['arguments'] ?? [], is_string(...), ARRAY_FILTER_USE_KEY);
            $tools ??= $this->toolsByName();
            $required = [...$required, ...$this->forTool($tools, $call['name'], $args)];
        }

        return array_values(array_unique($required));
    }

    /**
     * Every tool a call can name, built once per request: an execute_tools
     * batch names up to 25 tools, and presenting every router for each of
     * them repeated the same work per call.
     *
     * @return array{reads: array<string, list<string>>, routers: array<string, list<BaseRouter>>}
     */
    private function toolsByName(): array
    {
        $reads = [];
        foreach (app(CapabilityRegistry::class)->definitions() as $definition) {
            if ($definition->effect === ActionEffect::Read) {
                $reads[$definition->toolName()] ??= $definition->scopes;
            }
        }
        $routers = [];
        foreach ([...StatamicMcpServer::CORE_TOOLS, ...StatamicMcpServer::SEARCHABLE_TOOLS, ...array_keys(ExtraTools::all())] as $class) {
            try {
                foreach (StatamicMcpServer::presented([$class]) as $tool) {
                    if ($tool instanceof BaseRouter) {
                        $routers[$tool->name()][] = $tool;
                    }
                }
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return ['reads' => $reads, 'routers' => $routers];
    }

    /**
     * @param  array{reads: array<string, list<string>>, routers: array<string, list<BaseRouter>>}  $tools
     * @param  array<string, mixed>  $arguments
     *
     * @return list<string>
     */
    private function forTool(array $tools, string $name, array $arguments): array
    {
        if (isset($tools['reads'][$name])) {
            return $tools['reads'][$name];
        }
        foreach ($tools['routers'][$name] ?? [] as $tool) {
            try {
                if (! $tool->eligibleForRegistration()) {
                    continue;
                }
                $action = is_string($arguments['action'] ?? null) ? $tool->declaredAction($arguments['action']) : null;
                $type = is_string($arguments['resource_type'] ?? null) ? $arguments['resource_type'] : null;
                if ($action === null || $tool->presentedFacet() !== ($action->writes() ? 'write' : 'read')
                    || ($type !== null && ! $action->appliesTo($type))) {
                    return [];
                }

                return array_map(fn (TokenScope|string $scope): string => $scope instanceof TokenScope ? $scope->value : $scope, $tool->describeCall($action->name, $arguments)->scopes);
            } catch (\Throwable $error) {
                report($error);
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $scopes
     * @param  bool  $invalidToken  A bearer token was presented and refused: RFC 6750
     *                              §3.1 `invalid_token`, so a client refreshes or
     *                              authorizes again instead of retrying it.
     */
    public function header(Request $request, array $scopes, bool $insufficient = false, bool $invalidToken = false): string
    {
        $header = 'Bearer realm="Statamic MCP"';
        if (config('statamic.mcp.oauth.enabled', true)) {
            $header = 'Bearer resource_metadata="' . $request->getSchemeAndHttpHost() . '/.well-known/oauth-protected-resource' . config()->string('statamic.mcp.web.path', '/mcp/statamic') . '"';
        }
        if ($insufficient) {
            $header .= ', error="insufficient_scope"';
        } elseif ($invalidToken) {
            $header .= ', error="invalid_token"';
        }
        if ($scopes !== []) {
            $header .= ', scope="' . implode(' ', $scopes) . '"';
        }

        return $header;
    }
}
