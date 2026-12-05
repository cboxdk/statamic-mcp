<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Actions\CapabilitySnapshot;
use Cboxdk\StatamicMcp\Actions\Operations\DatabaseOperationStore;
use Cboxdk\StatamicMcp\Contracts\TokenStore;
use Cboxdk\StatamicMcp\OAuth\Drivers\DatabaseOAuthDriver;
use Cboxdk\StatamicMcp\Storage\Tokens\DatabaseTokenStore;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Monolog\Handler\StreamHandler;

function mcpDoctorReport(): array
{
    Artisan::call('mcp:doctor', ['--json' => true]);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('reports a read-only preflight without claiming end-to-end verification', function () {
    config(['statamic.mcp.web.enabled' => false]);
    $before = config('statamic.mcp');
    $report = mcpDoctorReport();
    expect($report['read_only'])->toBeTrue()->and($report['schema'])->toBe(1)
        ->and(config('statamic.mcp'))->toBe($before);
    expect(implode(' ', $report['notes']))->toContain('No write, network or lock probe', 'does not migrate anything');
});

it('can be all green for disabled transports and valid local or public endpoints', function (bool $http, string $url, bool $debug) {
    config(['statamic.mcp.web.enabled' => $http, 'app.url' => $url, 'app.debug' => $debug,
        'statamic.mcp.profiles.http' => $http ? 'read_only' : null, 'statamic.mcp.profiles.stdio' => null,
        'statamic.mcp.web.require_https' => ! $debug, 'statamic.mcp.web.allowed_origins' => []]);
    $report = mcpDoctorReport();
    expect($report['ok'])->toBeTrue()
        ->and(array_unique(array_column($report['checks'], 'status')))->toBe(['pass']);
})->with([[false, 'http://localhost', true], [true, 'http://localhost', true], [true, 'https://cms.example.com', false]]);

it('never treats loopback HTTP as production TLS', function () {
    app()->instance('env', 'production');
    config(['statamic.mcp.web.enabled' => true, 'app.url' => 'http://127.0.0.1', 'app.debug' => true]);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['http.canonical_url']['status'])->toBe('fail')
        ->and($checks['http.debug']['status'])->toBe('fail');
});

it('rejects remote deployment hazards without printing the supplied secrets', function () {
    config(['statamic.mcp.web.enabled' => true, 'app.url' => 'https://credential-secret@example.test',
        'statamic.mcp.profiles.http' => null, 'statamic.mcp.web.require_https' => false,
        'statamic.mcp.web.allowed_origins' => ['*'], 'statamic.mcp.security.url_import.block_private_ips' => false,
        'statamic.mcp.stdio.token' => 'private-token-secret']);
    expect(Artisan::call('mcp:doctor', ['--json' => true]))->toBe(1);
    $output = Artisan::output();
    expect($output)->not->toContain('credential-secret')->not->toContain('private-token-secret');
    $checks = collect(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['checks'])->keyBy('id');
    foreach (['http.canonical_url', 'profile.http', 'http.require_https', 'http.origins', 'security.url_import.block_private_ips'] as $id) {
        expect($checks[$id]['status'])->toBe('fail');
    }
});

it('does not mistake a truthy non-boolean HTTP setting for disabled transport', function () {
    config(['statamic.mcp.web.enabled' => 'true', 'app.url' => 'http://example.test']);
    $report = mcpDoctorReport();
    $checks = collect($report['checks'])->keyBy('id');
    expect($report['ok'])->toBeFalse()->and($checks['transport.http_config']['status'])->toBe('fail')
        ->and($checks['http.canonical_url']['status'])->toBe('fail');
});

it('refuses local security stores for an explicitly shared deployment', function () {
    config(['statamic.mcp.operations.multi_node' => true]);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['storage.multi_node']['status'])->toBe('fail');
    config(['statamic.mcp.stores.tokens' => DatabaseTokenStore::class,
        'statamic.mcp.stores.operations' => DatabaseOperationStore::class,
        'statamic.mcp.oauth.driver' => DatabaseOAuthDriver::class]);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['storage.multi_node']['status'])->toBe('warn');

    // A v3 config has no operations store; the runtime then uses the file store.
    $stores = config('statamic.mcp.stores');
    unset($stores['operations']);
    config(['statamic.mcp.stores' => $stores]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['storage.multi_node']['status'])->toBe('fail');
});

it('fails unsupported durable audit and revocation contracts without resolving their drivers', function () {
    config(['statamic.mcp.stores.audit' => stdClass::class, 'statamic.mcp.oauth.driver' => stdClass::class]);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['storage.audit_contract']['status'])->toBe('fail')
        ->and($checks['storage.oauth_revocation']['status'])->toBe('fail');
});

it('flags non-origin URLs and local locks without testing external connectivity', function () {
    config(['statamic.mcp.web.enabled' => true, 'statamic.mcp.web.allowed_origins' => ['https://example.test/path'],
        'statamic.mcp.operations.multi_node' => true, 'statamic.mcp.oauth.lock_store' => 'array']);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['http.origins']['status'])->toBe('fail')
        ->and($checks['storage.shared_lock']['status'])->toBe('fail');
});

it('fails debug mode on a public endpoint and warns when every proxy is trusted', function () {
    config(['statamic.mcp.web.enabled' => true, 'app.url' => 'https://cms.example.com', 'app.debug' => true]);
    TrustProxies::at('*');
    try {
        $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    } finally {
        TrustProxies::flushState();
    }
    expect($checks['http.debug']['status'])->toBe('fail')
        ->and($checks['http.trusted_proxies']['status'])->toBe('warn');

    config(['app.debug' => false]);
    TrustProxies::at(['10.0.0.1']);
    try {
        $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    } finally {
        TrustProxies::flushState();
    }
    expect($checks['http.debug']['status'])->toBe('pass')
        ->and($checks['http.trusted_proxies']['status'])->toBe('pass');
});

it('fails a stdout log channel when stdio is configured, through a stack', function () {
    config(['statamic.mcp.profiles.stdio' => 'editor', 'logging.default' => 'stack',
        'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single', 'console']],
        'logging.channels.console' => ['driver' => 'monolog', 'handler' => StreamHandler::class, 'with' => ['stream' => 'php://stdout']],
        'logging.deprecations.channel' => 'null']);
    $check = collect(mcpDoctorReport()['checks'])->keyBy('id')['stdio.stdout'];
    expect($check['status'])->toBe('fail')->and($check['message'])->toContain('console')->not->toContain('single');

    // stderr is where diagnostics belong.
    config(['logging.channels.console.with.stream' => 'php://stderr']);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['stdio.stdout']['status'])->toBe('pass');

    // Without a stdio profile the server never runs over stdio.
    config(['logging.channels.console.with.stream' => 'php://stdout', 'statamic.mcp.profiles.stdio' => null]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['stdio.stdout']['status'])->toBe('pass');
});

it('counts tokens that outlive the lifetime cap and tokens carrying a retired content scope', function () {
    config(['statamic.mcp.security.max_token_lifetime_days' => 30]);
    $store = app(TokenStore::class);
    $store->create('u1', 'Old forever', hash('sha256', 'a'), ['entries:read'], null);
    $store->create('u1', 'Old long', hash('sha256', 'b'), ['content:read', 'entries:read'], now()->addYear());
    $store->create('u1', 'Fine', hash('sha256', 'c'), ['entries:read'], now()->addDays(10));

    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['tokens.lifetime_cap']['status'])->toBe('warn')
        ->and($checks['tokens.lifetime_cap']['message'])->toStartWith('2 token(s)')
        ->and($checks['migration.inert_scopes']['status'])->toBe('warn')
        ->and($checks['migration.inert_scopes']['message'])->toStartWith('1 token(s)');

    config(['statamic.mcp.security.max_token_lifetime_days' => null]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id'))->not->toHaveKey('tokens.lifetime_cap');
});

it('counts v3 OAuth tokens without a resource binding, which v4 refuses', function () {
    $store = app(TokenStore::class);
    $store->create('u1', 'Legacy (OAuth)', hash('sha256', 'a'), ['entries:read'], null, 'client-1', 'Client');
    $store->create('u1', 'Current (OAuth)', hash('sha256', 'b'), ['entries:read'], null, 'client-2', 'Client',
        new CapabilitySnapshot([], resource: 'http://localhost/mcp/statamic'));

    $check = collect(mcpDoctorReport()['checks'])->keyBy('id')['migration.unbound_oauth'];
    expect($check['status'])->toBe('warn')
        ->and($check['message'])->toStartWith('1 OAuth token(s)')->toContain('authorize the client again')
        ->not->toContain('next refresh');
});

it('warns when an explicit approval list leaves floor actions ungated', function () {
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['approvals.floor']['status'])->toBe('pass');

    config(['statamic.mcp.confirmation.actions.users' => ['create', 'update', 'delete', 'assign-role']]);
    $check = collect(mcpDoctorReport()['checks'])->keyBy('id')['approvals.floor'];
    expect($check['status'])->toBe('warn')
        ->and($check['message'])->toContain('users without activate', 'set the domain to []');

    config(['statamic.mcp.confirmation.actions.users' => []]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['approvals.floor']['status'])->toBe('pass');
});

it('warns when approvals are on but Statamic elevated sessions are off', function () {
    config(['statamic.mcp.confirmation.enabled' => true, 'statamic.users.elevated_sessions_enabled' => false]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['approvals.elevated_session']['status'])->toBe('warn');

    config(['statamic.users.elevated_sessions_enabled' => true]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id')['approvals.elevated_session']['status'])->toBe('pass');

    config(['statamic.mcp.confirmation.enabled' => false]);
    expect(collect(mcpDoctorReport()['checks'])->keyBy('id'))->not->toHaveKey('approvals.elevated_session');
});

it('applies the runtime defaults to v4 keys missing from a config published under v3', function () {
    // mergeConfigFrom only merges top-level keys, so a v3 config lacks these nested v4 keys.
    $security = config('statamic.mcp.security');
    unset($security['url_import'], $security['max_input_bytes'], $security['max_input_values'], $security['max_input_depth']);
    $oauth = config('statamic.mcp.oauth');
    unset($oauth['cimd_block_private_ips']);
    config(['statamic.mcp.security' => $security, 'statamic.mcp.oauth' => $oauth]);

    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    foreach (['security.url_import.block_private_ips', 'oauth.cimd_block_private_ips', 'budget.max_input_bytes',
        'budget.max_input_values', 'budget.max_input_depth'] as $id) {
        expect($checks[$id]['status'])->toBe('pass');
    }

    // An explicit unsafe value still fails; only a missing key gets the default.
    config(['statamic.mcp.oauth.cimd_block_private_ips' => null, 'statamic.mcp.security.max_input_values' => null]);
    $checks = collect(mcpDoctorReport()['checks'])->keyBy('id');
    expect($checks['oauth.cimd_block_private_ips']['status'])->toBe('fail')
        ->and($checks['budget.max_input_values']['status'])->toBe('fail');
});
