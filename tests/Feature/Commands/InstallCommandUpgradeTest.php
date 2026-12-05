<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Actions\Operations\DatabaseOperationStore;
use Cboxdk\StatamicMcp\Console\InstallCommand;
use Cboxdk\StatamicMcp\Contracts\TokenStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->originalBase = base_path();
    $this->clientBase = sys_get_temp_dir() . '/mcp-install-v4-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->clientBase . '/.claude');
    app()->setBasePath($this->clientBase);
    // Detection inspects the host (/Applications, PATH, home); a developer's Mac
    // would otherwise answer differently from CI. Tests opt in to clients explicitly.
    app(Kernel::class)->registerCommand(new class extends InstallCommand
    {
        protected function detectAiAgents(): array
        {
            return [];
        }
    });
    Process::preventStrayProcesses();
});

afterEach(function () {
    app()->setBasePath($this->originalBase);
    File::deleteDirectory($this->clientBase);
});

function seedV3Token(string $name, array $scopes): string
{
    return app(TokenStore::class)->create('owner-1', $name, hash('sha256', $name . random_bytes(8)), $scopes, null)->id;
}

it('lists the tokens v4 affects, revokes those that stopped working and narrows the rest', function () {
    $wildcard = seedV3Token('Old full access', ['*']);
    $adminOnly = seedV3Token('Old admin only', ['users:write']);
    $admin = seedV3Token('Old admin', ['users:read', 'users:write']);
    $editor = seedV3Token('Editor', ['entries:read', 'entries:write']);
    $clean = seedV3Token('Reader', ['entries:read']);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'editor', '--skip-migrations' => true])
        ->expectsOutputToContain('Upgrading Statamic MCP Server')
        ->expectsOutputToContain('was replaced by an :admin scope')
        ->expectsOutputToContain('needs entries:publish, entries:delete to publish or delete')
        ->expectsConfirmation('Apply the 3 revoke/narrow step(s) now? Nothing gains access; revoked owners create a new token or authorize the client again.', 'yes')
        ->assertExitCode(0);

    $store = app(TokenStore::class);
    expect($store->find($wildcard))->toBeNull()
        ->and($store->find($adminOnly))->toBeNull()
        // users:read still works in v4; only the dead users:write goes.
        ->and($store->find($admin)?->scopes)->toBe(['users:read'])
        // Losing publish/delete does not stop a token from editing: it stays.
        ->and($store->find($editor))->not->toBeNull()
        ->and($store->find($clean))->not->toBeNull();
});

it('keeps every token when the operator declines', function () {
    $wildcard = seedV3Token('Old full access', ['*']);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--skip-migrations' => true])
        ->expectsConfirmation('Apply the 1 revoke/narrow step(s) now? Nothing gains access; revoked owners create a new token or authorize the client again.', 'no')
        ->expectsOutputToContain('Run php artisan mcp:migrate-v4 --apply when ready.')
        ->assertExitCode(0);

    expect(app(TokenStore::class)->find($wildcard))->not->toBeNull();
});

it('asks before migrating client rules and writes v4 agent guidance', function (bool $approve) {
    $path = base_path('.claude/settings.json');
    $before = '{"permissions":{"allow":["mcp__statamic__statamic-entries"]}}';
    File::put($path, $before);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--skip-migrations' => true])
        ->expectsConfirmation('Migrate these project-local client permission rules? Only reads stay auto-approved; a .pre-mcp-v4 backup is saved.', $approve ? 'yes' : 'no')
        ->assertExitCode(0);

    if ($approve) {
        expect(json_decode(File::get($path), true)['permissions']['allow'])->toBe(['mcp__statamic__statamic-entries-read'])
            ->and(File::get($path . '.pre-mcp-v4'))->toBe($before);
    } else {
        expect(File::get($path))->toBe($before)
            ->and(file_exists($path . '.pre-mcp-v4'))->toBeFalse();
    }
    expect(File::get(base_path('.ai/guidelines/statamic-mcp.md')))
        ->toContain('statamic-discover', 'write_entry', 'expected_version')
        ->not->toContain('statamic-system-schema', 'statamic_agent', '140+');
})->with([true, false]);

it('fails an upgrade when client settings cannot be migrated', function () {
    File::put(base_path('.claude/settings.json'), 'invalid-json');
    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--skip-migrations' => true])
        ->expectsOutputToContain('Not migrated.')
        ->assertExitCode(1);
    expect(File::get(base_path('.claude/settings.json')))->toBe('invalid-json');
});

function installWithDetectedClients(): void
{
    app(Kernel::class)->registerCommand(new class extends InstallCommand
    {
        protected function detectAiAgents(): array
        {
            return array_fill_keys(['Claude Code', 'Cursor', 'Cline'], []);
        }

        protected function selectTargetAgents(array $availableAgents): array
        {
            return array_keys($availableAgents);
        }
    });
}

it('merges project client files idempotently without a second CLI registration or guessed Cline settings', function () {
    installWithDetectedClients();
    File::put(base_path('.cursorrules'), 'Keep my project rules.');
    File::put(base_path('.mcp.json'), '{"mcpServers":{"other":{"command":"other","env":{}}},"extra":true}');
    $options = ['--profile' => 'read_only', '--skip-migrations' => true, '--force' => true];
    $this->artisan('mcp:statamic:install', $options)->assertExitCode(0);
    $first = File::get(base_path('.cursorrules'));
    File::append(base_path('.cursorrules'), "\nKeep my trailing rules.");
    $this->artisan('mcp:statamic:install', $options)->assertExitCode(0);
    expect(File::get(base_path('.cursorrules')))->toBe($first . "\nKeep my trailing rules.")
        ->and(substr_count($first, '<!-- statamic-mcp:start -->'))->toBe(1)
        ->and($first)->toStartWith('Keep my project rules.');
    foreach (['.mcp.json', '.cursor/mcp.json'] as $path) {
        $config = json_decode(File::get(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
        expect($config['mcpServers']['statamic'])->toBe(['command' => 'php',
            'args' => [base_path('artisan'), 'mcp:start', 'statamic'],
            'env' => ['STATAMIC_MCP_STDIO_PROFILE' => 'read_only']]);
    }
    $claude = json_decode(File::get(base_path('.mcp.json')), flags: JSON_THROW_ON_ERROR);
    expect($claude->extra)->toBeTrue()->and($claude->mcpServers->other->env)->toBeInstanceOf(stdClass::class)
        ->and(File::exists(base_path('.vscode/settings.json')))->toBeFalse();
    Process::assertNothingRan();
});

it('preserves malformed client JSON and malformed Cursor blocks even with force', function (string $json) {
    installWithDetectedClients();
    File::put(base_path('.mcp.json'), $json);
    $rules = "Before\n<!-- statamic-mcp:start -->\nMissing end";
    File::put(base_path('.cursorrules'), $rules);
    $this->artisan('mcp:statamic:install', ['--profile' => 'read_only', '--skip-migrations' => true, '--force' => true])
        ->expectsOutputToContain('Invalid JSON object')->expectsOutputToContain('Malformed Statamic MCP block')->assertExitCode(0);
    expect(File::get(base_path('.mcp.json')))->toBe($json)
        ->and(File::get(base_path('.cursorrules')))->toBe($rules)
        ->and(File::exists(base_path('.cursor/mcp.json')))->toBeFalse();
})->with(['invalid-json', '[]', '{"mcpServers":[]}']);

it('does not report readiness when doctor fails', function () {
    config(['statamic.mcp.security.max_input_depth' => 0]);
    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--skip-migrations' => true])
        ->expectsOutputToContain('MCP is not ready')->assertExitCode(1);
});

it('refuses installation with cached configuration before writing a different profile', function () {
    File::put(base_path('.env'), "STATAMIC_MCP_STDIO_PROFILE=read_only\n");
    // Laravel records this at bootstrap; creating a cache file afterwards
    // does not represent an application that was booted from that cache.
    app()->instance('config_loaded_from_cache', true);

    $this->artisan('mcp:statamic:install', ['--profile' => 'operator', '--skip-migrations' => true])
        ->expectsOutputToContain('Run php artisan config:clear before installing')->assertExitCode(1);

    expect(File::get(base_path('.env')))->toBe("STATAMIC_MCP_STDIO_PROFILE=read_only\n")
        ->and(File::exists(base_path('.ai/guidelines/statamic-mcp.md')))->toBeFalse();
});

it('refuses an upgrade with HTTP enabled but no HTTP profile, and saves an explicit one', function () {
    File::put(base_path('.env'), "STATAMIC_MCP_WEB_ENABLED=true\n");
    config(['statamic.mcp.web.enabled' => true, 'statamic.mcp.profiles.http' => null]);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--skip-migrations' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Choose --http-profile=')->assertExitCode(1);
    expect(File::get(base_path('.env')))->toBe("STATAMIC_MCP_WEB_ENABLED=true\n");

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--http-profile' => 'editor', '--skip-migrations' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Saved STATAMIC_MCP_HTTP_PROFILE=editor');
    expect(File::get(base_path('.env')))->toContain("STATAMIC_MCP_HTTP_PROFILE=editor\n", "STATAMIC_MCP_STDIO_PROFILE=read_only\n")
        ->and(config('statamic.mcp.profiles.http'))->toBe('editor');
});

/** Stands in for Laravel's migrate so the installer's handling of its answer can be tested. */
function fakeMigrate(int $exitCode): object
{
    $migrate = new class extends Command
    {
        protected $signature = 'migrate {--force}';

        public int $exitCode = 0;

        /** @var list<bool> */
        public array $forced = [];

        public function handle(): int
        {
            $this->forced[] = (bool) $this->option('force');

            return $this->exitCode;
        }
    };
    $migrate->exitCode = $exitCode;
    app(Kernel::class)->registerCommand($migrate);

    return $migrate;
}

it('fails the install when migrations fail instead of reporting success', function () {
    config(['statamic.mcp.stores.operations' => DatabaseOperationStore::class]);
    $migrate = fakeMigrate(1);
    File::put(base_path('.claude/settings.json'), '{"permissions":{"allow":["mcp__statamic__statamic-entries"]}}');

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--no-interaction' => true])
        ->expectsOutputToContain('Migrations did not complete')
        ->doesntExpectOutputToContain('Migrations completed successfully')
        ->assertExitCode(1);

    expect($migrate->forced)->toBe([true])
        ->and(File::exists(base_path('.claude/settings.json.pre-mcp-v4')))->toBeFalse()
        ->and(File::exists(base_path('.ai/guidelines/statamic-mcp.md')))->toBeFalse();
});

it('forces migrate on an upgrade without overwriting configuration, and only with --force on a fresh install', function () {
    config(['statamic.mcp.stores.operations' => DatabaseOperationStore::class]);
    $migrate = fakeMigrate(0);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--no-interaction' => true])
        ->expectsOutputToContain('Migrations completed successfully')
        ->doesntExpectOutputToContain('Publishing configuration')
        ->assertExitCode(0);
    File::deleteDirectory(base_path('.ai'));
    $this->artisan('mcp:statamic:install', ['--profile' => 'read_only', '--no-interaction' => true]);

    expect($migrate->forced)->toBe([true, false]);
});

it('merges into an existing stdio entry, keeps its extra env and backs up the original', function () {
    installWithDetectedClients();
    $before = json_encode(['mcpServers' => ['statamic' => [
        'type' => 'stdio', 'command' => 'php', 'args' => ['artisan', 'mcp:start', 'statamic'],
        'env' => ['APP_ENV' => 'local', 'STATAMIC_MCP_STDIO_TOKEN' => 'secret-token'],
    ]]], JSON_PRETTY_PRINT);
    File::put(base_path('.mcp.json'), $before);
    chmod(base_path('.mcp.json'), 0644);

    $this->artisan('mcp:statamic:install', ['--profile' => 'editor', '--skip-migrations' => true, '--force' => true])->assertExitCode(0);

    $entry = json_decode(File::get(base_path('.mcp.json')), true, flags: JSON_THROW_ON_ERROR)['mcpServers']['statamic'];
    expect($entry)->toBe(['type' => 'stdio', 'command' => 'php', 'args' => [base_path('artisan'), 'mcp:start', 'statamic'],
        'env' => ['APP_ENV' => 'local', 'STATAMIC_MCP_STDIO_TOKEN' => 'secret-token', 'STATAMIC_MCP_STDIO_PROFILE' => 'editor']])
        ->and(File::get(base_path('.mcp.json.pre-mcp-v4')))->toBe($before)
        ->and(fileperms(base_path('.mcp.json.pre-mcp-v4')) & 0777)->toBe(0600)
        ->and(fileperms(base_path('.mcp.json')) & 0777)->toBe(0644);

    // A later run keeps the first backup instead of replacing it.
    $this->artisan('mcp:statamic:install', ['--profile' => 'read_only', '--skip-migrations' => true, '--force' => true])->assertExitCode(0);
    expect(File::get(base_path('.mcp.json.pre-mcp-v4')))->toBe($before)
        ->and(json_decode(File::get(base_path('.mcp.json')), true)['mcpServers']['statamic']['env']['STATAMIC_MCP_STDIO_PROFILE'])->toBe('read_only');
});

it('leaves an HTTP statamic entry alone and says so', function () {
    installWithDetectedClients();
    $before = '{"mcpServers":{"statamic":{"url":"https://site.example/mcp/statamic","headers":{"Authorization":"Bearer abc"}}}}';
    File::put(base_path('.mcp.json'), $before);

    $this->artisan('mcp:statamic:install', ['--profile' => 'read_only', '--skip-migrations' => true, '--force' => true])
        ->expectsOutputToContain('connects over HTTP (url); it was left unchanged')
        ->assertExitCode(0);

    expect(File::get(base_path('.mcp.json')))->toBe($before)
        ->and(File::exists(base_path('.mcp.json.pre-mcp-v4')))->toBeFalse();
});

it('does not count a client whose HTTP entry it left alone as configured', function () {
    installWithDetectedClients();
    $http = '{"mcpServers":{"statamic":{"url":"https://site.example/mcp/statamic"}}}';
    File::put(base_path('.mcp.json'), $http);
    File::ensureDirectoryExists(base_path('.cursor'));
    File::put(base_path('.cursor/mcp.json'), $http);

    $this->artisan('mcp:statamic:install', ['--profile' => 'read_only', '--skip-migrations' => true, '--force' => true])
        ->expectsOutputToContain('Changed no AI assistant configuration')
        ->doesntExpectOutputToContain('Wrote MCP client configuration')
        ->assertExitCode(0);

    expect(File::get(base_path('.cursor/mcp.json')))->toBe($http);
});

it('reports only what an upgrade actually did', function () {
    File::put(base_path('.claude/settings.json'), '{"permissions":{"allow":["mcp__statamic__statamic-entries"]}}');
    config(['statamic.mcp.web.enabled' => true]);

    $this->artisan('mcp:statamic:install', ['--upgrade' => true, '--profile' => 'read_only', '--http-profile' => 'editor', '--skip-migrations' => true])
        ->expectsConfirmation('Migrate these project-local client permission rules? Only reads stay auto-approved; a .pre-mcp-v4 backup is saved.', 'no')
        ->expectsOutputToContain('These client permission rules were NOT changed')
        ->expectsOutputToContain('Kept your existing MCP server configuration')
        ->expectsOutputToContain('Changed no AI assistant configuration')
        ->expectsOutputToContain('Web MCP uses the editor profile')
        ->doesntExpectOutputToContain('Published MCP server configuration')
        ->doesntExpectOutputToContain('STATAMIC_MCP_HTTP_PROFILE=read_only')
        ->assertExitCode(0);

    expect(File::exists(base_path('.claude/settings.json.pre-mcp-v4')))->toBeFalse();
});
