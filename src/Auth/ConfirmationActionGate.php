<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Auth;

use Cboxdk\StatamicMcp\Integration\IntegrationRegistry;

/**
 * Resolves whether a (domain, action) pair needs a person's approval in the
 * Control Panel, based on `statamic.mcp.confirmation.actions`.
 *
 * A listed domain uses its own list, so `[]` turns the gate off for it. A
 * domain not listed uses `default` (itself `['delete']` when missing) plus the
 * built-in floor below, so a config published before a domain got its floor
 * still gates what the floor covers. The `*` wildcard gates every action.
 */
class ConfirmationActionGate
{
    /**
     * Actions gated in a domain the config does not list. Each of these
     * users actions can hand an account to someone else: a new account with
     * roles, a changed email or password, roles added, an account switched
     * back on.
     */
    private const FLOOR = [
        'users' => ['create', 'update', 'activate', 'assign_role'],
        'forms' => ['delete_submission'],
        'system' => ['reindex'],
    ];

    public static function gates(string $domain, string $action): bool
    {
        /** @var array<string, array<int, string>> $map */
        $map = config('statamic.mcp.confirmation.actions', []);

        $gated = $map[$domain] ?? array_merge($map['default'] ?? ['delete'], self::FLOOR[$domain] ?? [],
            app(IntegrationRegistry::class)->approvals($domain));
        // v3 configs spelled it with a hyphen in their commented examples.
        $gated = array_map(static fn (string $listed): string => $listed === 'assign-role' ? 'assign_role' : $listed, $gated);

        // Published configs already gate blueprint writes. Fieldsets share that policy.
        $blueprintAction = $domain === 'blueprints' ? match ($action) {
            'create_fieldset' => 'create',
            'update_fieldset' => 'update',
            'delete_fieldset' => 'delete',
            default => $action,
        } : $action;

        return in_array('*', $gated, true) || in_array($action, $gated, true) || in_array($blueprintAction, $gated, true);
    }

    /**
     * Floor actions an explicitly listed domain leaves ungated, by domain.
     * An explicit `[]` is an opt-out and is not reported, nor is `*`.
     *
     * @return array<string, list<string>>
     */
    public static function floorGaps(): array
    {
        $map = config('statamic.mcp.confirmation.actions', []);
        $gaps = [];
        foreach (self::FLOOR as $domain => $floor) {
            $listed = is_array($map) ? ($map[$domain] ?? null) : null;
            if (! is_array($listed) || $listed === [] || in_array('*', $listed, true)) {
                continue;
            }
            $missing = array_values(array_filter($floor, static fn (string $action): bool => ! self::gates($domain, $action)));
            if ($missing !== []) {
                $gaps[$domain] = $missing;
            }
        }

        return $gaps;
    }

    /** Explicit config wins; otherwise approvals are on in production only. */
    public static function enabled(): bool
    {
        $enabled = config('statamic.mcp.confirmation.enabled');
        if ($enabled !== null) {
            return (bool) $enabled;
        }

        return app()->environment('production');
    }
}
