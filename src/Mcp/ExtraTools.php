<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp;

use Cboxdk\StatamicMcp\Integration\IntegrationRegistry;
use Cboxdk\StatamicMcp\Mcp\Tools\BaseRouter;
use InvalidArgumentException;

/**
 * Tools other packages add to the Statamic MCP server.
 *
 * A package registers its own tools from its service provider, or an operator
 * lists them in `statamic.mcp.extra_tools`. They are served exactly like the
 * built-in routers: listed in the catalog or reached through search_tools, and
 * gated by the same web toggle, token scope, Statamic permissions, resource
 * policy, confirmation gate and audit log — because they must be routers.
 *
 * A router's token scope is derived from its domain (`{domain}:read|write`).
 * A domain this package has no scope for would otherwise require none, so a
 * token can never reach an extra tool whose domain has no scope: a third-party
 * tool must not be reachable by a token that was not meant for it. (In v3 a
 * full-access token could; v4 has no wildcard scope, see TokenService::hasScope.)
 */
final class ExtraTools
{
    /**
     * Register a tool.
     *
     * Call it from a service provider's boot() method. Searchable by default,
     * so the tool costs a client nothing until it is asked for.
     *
     * @param  string  $class  a class extending BaseRouter; anything else is refused
     */
    public static function register(string $class, bool $searchable = true): void
    {
        self::registry()->registerLegacy(self::canonical($class), $searchable);
    }

    /**
     * Extra tools listed in the catalog at connect time.
     *
     * @return list<class-string<BaseRouter>>
     */
    public static function core(): array
    {
        return array_keys(array_filter(self::all(), fn (bool $searchable): bool => ! $searchable));
    }

    /**
     * Extra tools reached through search_tools and execute_tools.
     *
     * @return list<class-string<BaseRouter>>
     */
    public static function searchable(): array
    {
        return array_keys(array_filter(self::all(), fn (bool $searchable): bool => $searchable));
    }

    /**
     * Every extra tool, keyed by class, valued by whether it is searchable.
     *
     * Config entries come first; a runtime registration of the same class wins.
     *
     * @return array<class-string<BaseRouter>, bool>
     */
    public static function all(): array
    {
        return [...self::fromConfig(), ...self::registry()->tools()];
    }

    /**
     * Whether the class was added by another package rather than shipped here.
     */
    public static function isRegistered(string $class): bool
    {
        // The registry is keyed by canonical class name, so a lookup with a
        // leading backslash or different case still matches. This matters
        // because the fail-closed scope and permission rules in
        // RouterHelpers::checkWebPermissions hang off this check.
        $key = class_exists($class) ? (new \ReflectionClass($class))->getName() : ltrim($class, '\\');

        return array_key_exists($key, self::all());
    }

    /**
     * Forget runtime registrations. For tests.
     */
    public static function flush(): void
    {
        self::registry()->flushLegacy();
    }

    private static function registry(): IntegrationRegistry
    {
        if (! app()->bound(IntegrationRegistry::class)) {
            app()->singleton(IntegrationRegistry::class);
        }

        return app(IntegrationRegistry::class);
    }

    /**
     * Entries from `statamic.mcp.extra_tools`: a class name (searchable), or
     * `['class' => …, 'searchable' => bool]`.
     *
     * @return array<class-string<BaseRouter>, bool>
     */
    private static function fromConfig(): array
    {
        $entries = config('statamic.mcp.extra_tools', []);

        if (! is_array($entries)) {
            throw new InvalidArgumentException('statamic.mcp.extra_tools must be an array of tool classes.');
        }

        $tools = [];

        foreach ($entries as $entry) {
            [$class, $searchable] = is_array($entry)
                ? [$entry['class'] ?? null, (bool) ($entry['searchable'] ?? true)]
                : [$entry, true];

            if (! is_string($class)) {
                throw new InvalidArgumentException('Each statamic.mcp.extra_tools entry needs a tool class name.');
            }

            $tools[self::canonical($class)] = $searchable;
        }

        return $tools;
    }

    /**
     * The canonical fully-qualified class name, so every registry key matches
     * what `static::class` yields at the call site regardless of how the class
     * was spelled (leading backslash, letter case).
     *
     * @return class-string<BaseRouter>
     */
    private static function canonical(string $class): string
    {
        self::assertRouter($class);

        return (new \ReflectionClass($class))->getName();
    }

    /**
     * @phpstan-assert class-string<BaseRouter> $class
     */
    private static function assertRouter(string $class): void
    {
        if (! class_exists($class) || ! is_subclass_of($class, BaseRouter::class)) {
            throw new InvalidArgumentException(
                "MCP extra tool [{$class}] must be a class extending " . BaseRouter::class
                . ', so the token scope, permission, resource policy and audit checks apply to it.'
            );
        }
        // A v3 router (getActions(), no actions()) loads, but every call would fail.
        if ((new \ReflectionMethod($class, 'actions'))->getDeclaringClass()->getName() === BaseRouter::class) {
            throw new InvalidArgumentException(
                "MCP extra tool [{$class}] declares no actions(). Since v4 a router declares each action in "
                . 'protected function actions(): array as RouterAction::read|edit|publish|delete|admin(...), '
                . 'replacing the v3 getActions(); see docs/extending/tools.md.'
            );
        }
    }
}
