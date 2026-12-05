<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Auth\ConfirmationActionGate;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    Config::set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    // Mirror the shipped defaults so each test starts from a known baseline.
    Config::set('statamic.mcp.confirmation.actions', [
        'default' => ['delete'],
        'blueprints' => ['create', 'generate', 'update', 'delete'],
    ]);
    Config::set('statamic.mcp.confirmation.enabled', true);
    Config::set('statamic.mcp.confirmation.ttl', 300);
    Config::set('statamic.mcp.security.force_web_mode', false);
});

// ---------------------------------------------------------------------------
// Defaults (regression guards — must not change without a major version bump)
// ---------------------------------------------------------------------------

it('gates delete on domains using the default list', function (): void {
    expect(ConfirmationActionGate::gates('entries', 'delete'))->toBeTrue();
});

it('does NOT gate update on entries by default', function (): void {
    expect(ConfirmationActionGate::gates('entries', 'update'))->toBeFalse();
});

it('gates create/generate/update/delete on blueprints (backwards-compat regression guard)', function (): void {
    expect(ConfirmationActionGate::gates('blueprints', 'create'))->toBeTrue();
    expect(ConfirmationActionGate::gates('blueprints', 'update'))->toBeTrue();
    expect(ConfirmationActionGate::gates('blueprints', 'delete'))->toBeTrue();

    // generate writes a blueprint to disk exactly as create does; it was
    // omitted from every write list, so a blueprints:read token could use it
    // to create blueprints (#56).
    expect(ConfirmationActionGate::gates('blueprints', 'generate'))->toBeTrue();
    foreach (['create_fieldset', 'update_fieldset', 'delete_fieldset'] as $action) {
        expect(ConfirmationActionGate::gates('blueprints', $action))->toBeTrue();
    }
    Config::set('statamic.mcp.confirmation.actions.blueprints', []);
    expect(ConfirmationActionGate::gates('blueprints', 'delete_fieldset'))->toBeFalse();
});

it('gates the users actions that can hand over an account, even when a published config has no users key', function (): void {
    // The baseline above has no users key, like a config published by v3.
    foreach (['create', 'update', 'activate', 'assign_role', 'delete'] as $action) {
        expect(ConfirmationActionGate::gates('users', $action))->toBeTrue($action);
    }
    foreach (['list', 'get', 'search', 'deactivate', 'remove_role'] as $action) {
        expect(ConfirmationActionGate::gates('users', $action))->toBeFalse($action);
    }

    // Listing the domain is how an operator chooses otherwise.
    Config::set('statamic.mcp.confirmation.actions.users', []);
    expect(ConfirmationActionGate::gates('users', 'update'))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Explicit per-domain configuration
// ---------------------------------------------------------------------------

it('honours explicit per-domain gating for entries.update', function (): void {
    Config::set('statamic.mcp.confirmation.actions.entries', ['update']);

    expect(ConfirmationActionGate::gates('entries', 'update'))->toBeTrue();
    // Not in the list → not gated.
    expect(ConfirmationActionGate::gates('entries', 'delete'))->toBeFalse();
});

it('disables all gates on a domain when set to an empty array', function (): void {
    Config::set('statamic.mcp.confirmation.actions.entries', []);

    expect(ConfirmationActionGate::gates('entries', 'delete'))->toBeFalse();
    expect(ConfirmationActionGate::gates('entries', 'update'))->toBeFalse();
    expect(ConfirmationActionGate::gates('entries', 'create'))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Fallback behaviour
// ---------------------------------------------------------------------------

it('falls back to the default list for domains not explicitly listed', function (): void {
    // No 'terms' key in config — should use 'default'.
    expect(ConfirmationActionGate::gates('terms', 'delete'))->toBeTrue();
    expect(ConfirmationActionGate::gates('terms', 'update'))->toBeFalse();
});

it('gates every action when the domain list contains the wildcard', function (): void {
    Config::set('statamic.mcp.confirmation.actions.entries', ['*']);

    expect(ConfirmationActionGate::gates('entries', 'list'))->toBeTrue();
    expect(ConfirmationActionGate::gates('entries', 'create'))->toBeTrue();
    expect(ConfirmationActionGate::gates('entries', 'update'))->toBeTrue();
    expect(ConfirmationActionGate::gates('entries', 'delete'))->toBeTrue();
    expect(ConfirmationActionGate::gates('entries', 'publish'))->toBeTrue();
});

it('turns approvals on in production only unless configured', function (): void {
    Config::set('statamic.mcp.confirmation.enabled', null);
    expect(ConfirmationActionGate::enabled())->toBeFalse();

    app()->detectEnvironment(fn () => 'production');
    expect(ConfirmationActionGate::enabled())->toBeTrue();

    Config::set('statamic.mcp.confirmation.enabled', false);
    expect(ConfirmationActionGate::enabled())->toBeFalse();
});

it('accepts the hyphenated assign-role from v3 config examples', function (): void {
    Config::set('statamic.mcp.confirmation.actions.users', ['create', 'update', 'delete', 'assign-role']);

    expect(ConfirmationActionGate::gates('users', 'assign_role'))->toBeTrue()
        ->and(ConfirmationActionGate::gates('users', 'activate'))->toBeFalse()
        ->and(ConfirmationActionGate::floorGaps())->toBe(['users' => ['activate']]);
});

it('reports floor actions an explicit list leaves ungated, but not an explicit opt-out', function (): void {
    Config::set('statamic.mcp.confirmation.actions.forms', ['create', 'update', 'delete']);
    Config::set('statamic.mcp.confirmation.actions.users', []);
    Config::set('statamic.mcp.confirmation.actions.system', ['*']);

    expect(ConfirmationActionGate::floorGaps())->toBe(['forms' => ['delete_submission']]);
});
