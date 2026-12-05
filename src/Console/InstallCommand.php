<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Console;

use Cboxdk\StatamicMcp\Actions\Operations\DatabaseOperationStore;
use Cboxdk\StatamicMcp\Auth\V4ClientPermissions;
use Cboxdk\StatamicMcp\Auth\V4TokenMigration;
use Cboxdk\StatamicMcp\Contracts\TokenStore;
use Cboxdk\StatamicMcp\OAuth\Drivers\DatabaseOAuthDriver;
use Cboxdk\StatamicMcp\Storage\Audit\DatabaseAuditStore;
use Cboxdk\StatamicMcp\Storage\Tokens\DatabaseTokenStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

class InstallCommand extends Command
{
    protected $signature = 'mcp:statamic:install {--profile= : Explicit stdio profile: read_only, editor or operator} {--http-profile= : Explicit HTTP profile when the HTTP endpoint is enabled: read_only, editor or operator} {--force : Overwrite existing configuration} {--upgrade : Treat this as an upgrade of an existing installation} {--skip-migrations : Skip database migrations} {--debug : Show debug information}';

    private string $stdioProfile;

    private ?string $httpProfile = null;

    /** What this run actually did, so the summary reports only that. */
    private bool $configPublished = false;

    private bool $migrationsRan = false;

    private int $clientsConfigured = 0;

    private bool $guidelinesWritten = false;

    protected $description = 'Install Statamic MCP Server, or upgrade an existing installation, and configure AI assistants';

    public function handle(): int
    {
        if (app()->configurationIsCached()) {
            $this->error('Run php artisan config:clear before installing, then rebuild the configuration cache after mcp:doctor passes.');

            return self::FAILURE;
        }

        $upgrading = $this->detectExistingInstallation();

        $profile = $this->option('profile') ?? config('statamic.mcp.profiles.stdio');
        if (! is_string($profile) || ! in_array($profile, self::PROFILES, true)) {
            if (! $this->input->isInteractive() || $this->option('profile') !== null) {
                $this->error('Choose --profile=read_only, --profile=editor or --profile=operator before installing.');

                return self::FAILURE;
            }
            $profile = $this->askForProfile();
        }
        $this->stdioProfile = $profile;

        // An enabled HTTP endpoint without a profile refuses every call, which
        // is what a v3 config upgraded without this setting would do.
        $httpOption = $this->option('http-profile');
        if ($httpOption !== null || config('statamic.mcp.web.enabled') === true) {
            $http = $httpOption ?? config('statamic.mcp.profiles.http');
            if (! is_string($http) || ! in_array($http, self::PROFILES, true)) {
                if (! $this->input->isInteractive() || $httpOption !== null) {
                    $this->error('The HTTP endpoint is enabled. Choose --http-profile=read_only, --http-profile=editor or --http-profile=operator before installing.');

                    return self::FAILURE;
                }
                $http = $this->askForProfile('http');
            }
            $this->httpProfile = $http;
        }

        $this->info(($upgrading ? 'Upgrading' : 'Installing') . ' Statamic MCP Server with stdio profile: ' . $profile);
        $this->newLine();

        if ($upgrading) {
            // An existing config is the operator's: keep it unless asked.
            $this->line('Existing installation found. Your configuration is kept; new settings fall back to the package defaults.');
            $this->newLine();
            if ($this->option('force')) {
                $this->publishConfiguration();
            }
        } else {
            $this->publishConfiguration();
        }

        $this->writeProfileToEnv('stdio', $this->stdioProfile);
        if ($this->httpProfile !== null) {
            $this->writeProfileToEnv('http', $this->httpProfile);
        }
        if (! $this->runMigrations($upgrading)) {
            return self::FAILURE;
        }

        if ($upgrading) {
            $this->reviewTokensForV4();
            if (! $this->reviewClientPermissionsForV4()) {
                return self::FAILURE;
            }
        }

        $this->configureAiAssistants();
        $this->createMcpGuidelines();

        $this->info('🩺 Checking the configuration (mcp:doctor)...');
        $doctor = $this->call('mcp:doctor');
        $this->newLine();

        if ($doctor !== self::SUCCESS) {
            $this->error('Configuration was written, but MCP is not ready. Fix the reported settings and run php artisan mcp:doctor again.');

            return $doctor;
        }
        $this->showCompletionMessage();

        return self::SUCCESS;
    }

    private const PROFILES = ['read_only', 'editor', 'operator'];

    protected function reviewClientPermissionsForV4(): bool
    {
        $migration = app(V4ClientPermissions::class);
        $reports = $migration->run();
        foreach ($reports as $report) {
            $this->line($report['path']);
            foreach ($report['changes'] as $change) {
                $this->line('  ' . $change);
            }
            if ($report['error'] !== null) {
                $this->error($report['error']);

                return false;
            }
        }
        if ($reports !== []) {
            if ($this->confirm('Migrate these project-local client permission rules? Only reads stay auto-approved; a .pre-mcp-v4 backup is saved.', false)) {
                foreach ($migration->run(true) as $report) {
                    if ($report['error'] !== null) {
                        $this->error($report['path'] . ': ' . $report['error']);

                        return false;
                    }
                }
                $this->info('✅ Client permission rules migrated; a .pre-mcp-v4 backup was saved next to each file.');
            } else {
                $this->line('These client permission rules were NOT changed. Review them with php artisan mcp:migrate-v4, then run it with --apply (which also carries out the token steps it lists).');
            }
        }
        $this->line('Review global client permissions, wildcard rules and servers named other than statamic manually. See UPGRADE.md.');

        return true;
    }

    /**
     * An installation exists when the config was published or tokens were
     * issued; either means a fresh install would overwrite someone's setup.
     */
    protected function detectExistingInstallation(): bool
    {
        if ($this->option('upgrade')) {
            return true;
        }

        if (File::exists(config_path('statamic/mcp.php'))) {
            return true;
        }

        try {
            return app(TokenStore::class)->listAll()->isNotEmpty();
        } catch (\Throwable) {
            return false;
        }
    }

    protected function askForProfile(string $transport = 'stdio'): string
    {
        $choice = select(
            label: $transport === 'http'
                ? 'What may AI assistants do through the HTTP endpoint? Tokens and Statamic permissions still apply.'
                : 'What may AI assistants do through the local (stdio) server?',
            options: [
                'read_only' => 'Read only: inspect content and structure, change nothing',
                'editor' => 'Editor: draft and edit unpublished entries',
                'operator' => 'Operator: everything your account may do, including administration',
            ],
            default: 'read_only',
        );

        return is_string($choice) && in_array($choice, self::PROFILES, true) ? $choice : 'read_only';
    }

    /**
     * Persist the chosen profile so `mcp:start` works without flags. An
     * existing value is only replaced after confirmation.
     */
    protected function writeProfileToEnv(string $transport, string $profile): void
    {
        $key = 'STATAMIC_MCP_' . strtoupper($transport) . '_PROFILE';
        $envPath = base_path('.env');
        if (! File::exists($envPath)) {
            $this->line("ℹ️  No .env file found. Set {$key}={$profile} in your environment.");
            $this->newLine();

            return;
        }

        $env = File::get($envPath);
        $line = $key . '=' . $profile;

        if (preg_match('/^' . $key . '=(.*)$/m', $env, $match) === 1) {
            if (trim($match[1]) === $profile) {
                return;
            }
            if (! $this->confirm("Change {$key} in .env from '" . trim($match[1]) . "' to '{$profile}'?", true)) {
                return;
            }
            File::put($envPath, (string) preg_replace('/^' . $key . '=.*$/m', $line, $env));
        } else {
            File::append($envPath, (str_ends_with($env, "\n") || $env === '' ? '' : "\n") . $line . "\n");
        }

        // Doctor runs in this process; .env changes do not reload Laravel config.
        config(["statamic.mcp.profiles.{$transport}" => $profile]);
        $this->info("✅ Saved {$line} to .env");
        $this->newLine();
    }

    /**
     * v4 narrowed what some v3 tokens may do. Show the same plan as
     * mcp:migrate-v4 and let the operator carry it out now, instead of
     * leaving token holders to discover it from a refusal. Nothing is
     * widened: changed scopes need consent.
     */
    protected function reviewTokensForV4(): void
    {
        $this->info('🔑 Reviewing tokens for v4 scope changes...');

        $migration = app(V4TokenMigration::class);
        try {
            $steps = $migration->plan(V4TokenMigration::UPGRADE);
        } catch (\Throwable) {
            $this->warn('⚠️  The token store could not be read; run php artisan mcp:doctor after fixing storage.');
            $this->newLine();

            return;
        }

        if ($steps === []) {
            $this->info('✅ No token is affected.');
            $this->newLine();

            return;
        }

        $this->table(['Action', 'Token', 'Owner', 'What changes in v4'], array_map(static fn (array $step): array => [
            $step['action'] === 'narrow' ? 'narrow → ' . implode(', ', $step['after'] ?? []) : $step['action'],
            $step['name'] . ($step['oauth_client_id'] !== null ? ' (OAuth)' : ''),
            $step['owner'],
            $step['reason'],
        ], $steps));

        $changing = count(array_filter($steps, static fn (array $step): bool => $step['action'] !== 'keep'));
        if ($changing === 0) {
            $this->newLine();

            return;
        }

        if ($this->confirm("Apply the {$changing} revoke/narrow step(s) now? Nothing gains access; revoked owners create a new token or authorize the client again.", false)) {
            try {
                $result = $migration->apply(V4TokenMigration::UPGRADE, $steps);
                $result['error'] === null
                    ? $this->info("✅ Applied {$result['applied']} step(s). Journal: {$result['journal']}")
                    : $this->error($result['error']);
            } catch (\Throwable) {
                $this->error('The migration journal could not be written, so nothing was changed.');
            }
        } else {
            $this->line('Nothing was changed. Run php artisan mcp:migrate-v4 --apply when ready.');
        }

        $this->newLine();
    }

    protected function publishConfiguration(): void
    {
        $this->info('📋 Publishing configuration...');

        $configExists = File::exists(config_path('statamic/mcp.php'));
        $forcePublish = $this->option('force');

        if ($configExists && ! $forcePublish) {
            if (! $this->confirm('Configuration already exists. Overwrite?')) {
                $this->info('⏭️  Skipping configuration publish.');
                $this->newLine();

                return;
            }

            // User confirmed overwrite — force the publish
            $forcePublish = true;
        }

        $this->call('vendor:publish', [
            '--tag' => 'statamic-mcp-config',
            '--force' => $forcePublish,
        ]);

        $this->configPublished = true;
        $this->info('✅ Configuration published successfully.');
        $this->newLine();
    }

    /**
     * An upgrade passes --force to migrate: the operator asked for it, and a
     * production migrate would otherwise answer its own prompt with "no" when
     * nobody is there to see it. --force on the installer stays about
     * overwriting configuration and client files.
     */
    protected function runMigrations(bool $upgrading): bool
    {
        if ($this->option('skip-migrations')) {
            $this->info('⏭️  Skipping migrations (--skip-migrations flag).');
            $this->newLine();

            return true;
        }

        if (! $this->requiresDatabaseMigrations()) {
            $this->info('⏭️  Skipping migrations — file-based storage drivers configured (no database needed).');
            $this->newLine();

            return true;
        }

        $this->info('🗄️  Running migrations...');

        try {
            $code = $this->call('migrate', [
                '--force' => $upgrading || (bool) $this->option('force'),
            ]);
        } catch (\Throwable $e) {
            $this->error('❌ Migration failed: ' . $e->getMessage());
            $code = self::FAILURE;
        }

        if ($code !== self::SUCCESS) {
            $this->error('❌ Migrations did not complete, so the MCP tables are not up to date. The installer stopped before reviewing tokens or writing client files.');
            $this->newLine();
            $this->warn('💡 Run php artisan migrate --force, then run this installer again.');
            $this->warn('💡 If you don\'t need database storage, set file-based drivers in config/statamic/mcp.php:');
            $this->line('   \'stores\' => [');
            $this->line('       \'tokens\' => \\Cboxdk\\StatamicMcp\\Storage\\Tokens\\FileTokenStore::class,');
            $this->line('       \'audit\'  => \\Cboxdk\\StatamicMcp\\Storage\\Audit\\FileAuditStore::class,');
            $this->line('       \'operations\' => \\Cboxdk\\StatamicMcp\\Actions\\Operations\\FileOperationStore::class,');
            $this->line('   ]');
            $this->warn('💡 Or re-run with: php artisan mcp:statamic:install --skip-migrations');

            return false;
        }

        $this->migrationsRan = true;
        $this->info('✅ Migrations completed successfully.');
        $this->newLine();

        return true;
    }

    /**
     * Check if any configured storage driver requires database migrations.
     */
    protected function requiresDatabaseMigrations(): bool
    {
        $tokenDriver = config('statamic.mcp.stores.tokens');
        $auditDriver = config('statamic.mcp.stores.audit');
        $oauthDriver = config('statamic.mcp.oauth.driver');
        $operationDriver = config('statamic.mcp.stores.operations');

        return (is_string($tokenDriver) && is_a($tokenDriver, DatabaseTokenStore::class, true))
            || (is_string($operationDriver) && is_a($operationDriver, DatabaseOperationStore::class, true))
            || (is_string($auditDriver) && is_a($auditDriver, DatabaseAuditStore::class, true))
            || (is_string($oauthDriver) && is_a($oauthDriver, DatabaseOAuthDriver::class, true));
    }

    protected function configureAiAssistants()
    {
        $this->info('🤖 Detecting AI assistants...');

        // Detect available AI agents/environments
        $availableAgents = $this->detectAiAgents();

        if (empty($availableAgents)) {
            $this->warn('No AI agents detected. You can manually configure them later.');
            $this->newLine();

            return;
        }

        $this->info('Found ' . count($availableAgents) . ' AI agent(s): ' . implode(', ', array_keys($availableAgents)));
        $this->newLine();

        // Ask user which agents to configure
        $selectedAgents = $this->selectTargetAgents($availableAgents);

        if (empty($selectedAgents)) {
            $this->info('No agents selected for configuration.');
            $this->newLine();

            return;
        }

        $this->info('🔧 Configuring selected AI assistants...');

        $projectPath = base_path();
        $configuredCount = 0;

        foreach ($selectedAgents as $agent) {
            $configured = false;

            switch ($agent) {
                case 'Claude Code':
                    $configured = $this->configureClaudeCode($projectPath);
                    break;
                case 'Cursor':
                    $configured = $this->configureCursor($projectPath);
                    break;
                case 'Cline':
                    $configured = $this->configureCline($projectPath);
                    break;
            }

            if ($configured) {
                $this->info("✅ {$agent} configuration created/updated");
                $configuredCount++;
            } else {
                $this->warn("⏭️  {$agent} configuration skipped");
            }
        }

        $this->clientsConfigured = $configuredCount;
        $this->info("Configured {$configuredCount} of " . count($selectedAgents) . ' selected agents.');
        $this->newLine();
    }

    protected function detectAiAgents(): array
    {
        $agents = [];

        // Detect Claude Code
        if ($this->detectClaudeCode()) {
            $agents['Claude Code'] = [
                'type' => 'claude-code',
                'detected' => true,
                'description' => 'Claude Code CLI or desktop app detected',
            ];
        }

        // Detect Cursor
        if ($this->detectCursor()) {
            $agents['Cursor'] = [
                'type' => 'cursor',
                'detected' => true,
                'description' => 'Cursor IDE detected',
            ];
        }

        // Detect Cline (VS Code extension)
        if ($this->detectCline()) {
            $agents['Cline'] = [
                'type' => 'cline',
                'detected' => true,
                'description' => 'VS Code with Cline extension detected',
            ];
        }

        return $agents;
    }

    protected function selectTargetAgents(array $availableAgents): array
    {
        if ($this->option('force')) {
            // If force option is used, configure all detected agents
            return array_keys($availableAgents);
        }

        // Use Laravel Prompts multiselect for interactive selection
        $choices = [];
        foreach ($availableAgents as $name => $info) {
            $choices[$name] = $name . ' - ' . $info['description'];
        }

        $selected = multiselect(
            label: 'Which AI assistants would you like to configure?',
            options: $choices,
            default: array_keys($choices), // Auto-select all detected agents
            required: false,
            hint: 'Use space to select/deselect, enter to confirm'
        );

        return $selected;
    }

    protected function detectClaudeCode(): bool
    {
        // Check for Claude CLI
        if ($this->detectClaudeCli()) {
            return true;
        }

        // Check for Claude desktop app
        $homeDir = $this->getHomeDirectory();
        $desktopPaths = [
            '/Applications/Claude.app',  // macOS
            $homeDir . '/Library/Application Support/Claude', // macOS config
            $homeDir . '/.config/claude', // Linux
            (isset($_SERVER['APPDATA']) ? $_SERVER['APPDATA'] . '/Claude' : null), // Windows
        ];

        foreach ($desktopPaths as $path) {
            if ($path && (File::exists($path) || File::isDirectory($path))) {
                return true;
            }
        }

        return false;
    }

    protected function detectCursor(): bool
    {
        // Check for Cursor application
        $cursorPaths = [
            '/Applications/Cursor.app', // macOS
            '/usr/local/bin/cursor', // Linux
            $this->which('cursor'), // Any system PATH
        ];

        foreach ($cursorPaths as $path) {
            if ($path && File::exists($path)) {
                return true;
            }
        }

        // Check if .cursorrules already exists (indicates Cursor usage)
        if (File::exists(base_path('.cursorrules'))) {
            return true;
        }

        return false;
    }

    protected function detectCline(): bool
    {
        // Check for VS Code installation
        $vscodePaths = [
            '/Applications/Visual Studio Code.app', // macOS
            '/usr/local/bin/code', // Linux
            $this->which('code'), // Any system PATH
        ];

        $vscodeInstalled = false;
        foreach ($vscodePaths as $path) {
            if ($path && File::exists($path)) {
                $vscodeInstalled = true;
                break;
            }
        }

        if (! $vscodeInstalled) {
            return false;
        }

        // Check for existing VS Code settings with Cline configuration
        $vscodeSettings = base_path('.vscode/settings.json');
        if (File::exists($vscodeSettings)) {
            $settings = json_decode(File::get($vscodeSettings), true) ?? [];
            if (isset($settings['cline.mcpServers'])) {
                return true;
            }
        }

        // If VS Code is installed, we assume Cline could be installed
        return true;
    }

    protected function which(string $command): ?string
    {
        try {
            $result = Process::run(['which', $command]);

            return $result->successful() ? trim($result->output()) : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function configureClaudeCode(string $projectPath): bool
    {
        // Claude Code reads project-local .mcp.json even when the CLI is not on PATH.
        return $this->configureClaudeCodeModern($projectPath);
    }

    protected function detectClaudeCli(): bool
    {
        try {
            if ($this->option('debug')) {
                $this->line('🐛 Debug: Checking for Claude CLI...');
            }

            // Check for claude command (handles aliases too)
            $result = Process::run(['bash', '-c', 'command -v claude']);
            if ($this->option('debug')) {
                $this->line("🐛 Debug: 'command -v claude' result: " . ($result->successful() ? 'SUCCESS' : 'FAILED'));
                $this->line("🐛 Debug: Output: '" . trim($result->output()) . "'");
                $this->line("🐛 Debug: Error: '" . trim($result->errorOutput()) . "'");
            }
            if ($result->successful()) {
                if ($this->option('debug')) {
                    $this->line('🐛 Debug: Claude CLI detected via command -v');
                }

                return true;
            }

            // Try alternative detection methods
            $alternatives = [
                ['which', 'claude'],
                ['bash', '-c', 'type claude'],
                ['bash', '-c', 'whereis claude'],
            ];

            foreach ($alternatives as $cmd) {
                $result = Process::run($cmd);
                if ($this->option('debug')) {
                    $this->line("🐛 Debug: '" . implode(' ', $cmd) . "' result: " . ($result->successful() ? 'SUCCESS' : 'FAILED'));
                    $this->line("🐛 Debug: Output: '" . trim($result->output()) . "'");
                }
                if ($result->successful() && ! empty(trim($result->output()))) {
                    $output = trim($result->output());

                    // Special handling for whereis which returns "claude:" format
                    if (str_contains($cmd[count($cmd) - 1], 'whereis') && $output === 'claude:') {
                        // whereis found it but didn't provide a path, skip this result
                        if ($this->option('debug')) {
                            $this->line('🐛 Debug: whereis found claude but no path, skipping');
                        }
                        continue;
                    }

                    if ($this->option('debug')) {
                        $this->line('🐛 Debug: Claude CLI detected via ' . implode(' ', $cmd));
                    }

                    return true;
                }
            }

            // Also check for Claude Code JetBrains plugin
            $jetbrainsPlugins = glob($this->getHomeDirectory() . '/Library/Application Support/JetBrains/*/plugins/claude-code-jetbrains-plugin');
            if ($this->option('debug')) {
                $this->line('🐛 Debug: JetBrains plugins found: ' . count($jetbrainsPlugins));
            }
            if (! empty($jetbrainsPlugins)) {
                if ($this->option('debug')) {
                    $this->line('🐛 Debug: Claude CLI detected via JetBrains plugin');
                }

                return true;
            }

            if ($this->option('debug')) {
                $this->line('🐛 Debug: No Claude CLI detected');
            }

            return false;
        } catch (\Exception $e) {
            if ($this->option('debug')) {
                $this->line('🐛 Debug: Exception during Claude CLI detection: ' . $e->getMessage());
            }

            return false;
        }
    }

    protected function configureClaudeCodeModern(string $projectPath): bool
    {
        // One registration, not a second `claude mcp add` after writing the file.
        return $this->writeClientConfig($projectPath . '/.mcp.json', $projectPath) === 'written';
    }

    protected function configureCursor(string $projectPath): bool
    {
        $cursorrules = base_path('.cursorrules');

        if (File::exists($cursorrules) && ! $this->option('force')) {
            if (! $this->confirm('.cursorrules file exists. Update it?')) {
                return false;
            }
        }

        $content = File::exists($cursorrules) ? File::get($cursorrules) : '';
        $start = '<!-- statamic-mcp:start -->';
        $end = '<!-- statamic-mcp:end -->';
        if (substr_count($content, $start) !== substr_count($content, $end) || substr_count($content, $start) > 1
            || (str_contains($content, $end) && strpos($content, $end) < strpos($content, $start))) {
            $this->warn('Malformed Statamic MCP block in .cursorrules. Repair its start/end markers before retrying.');

            return false;
        }
        $written = $this->writeClientConfig($projectPath . '/.cursor/mcp.json', $projectPath);
        if ($written === 'failed') {
            return false;
        }
        $block = $start . "\n" . $this->getCursorRulesContent($projectPath) . "\n" . $end;
        $content = str_contains($content, $start)
            ? substr_replace($content, $block, strpos($content, $start), strpos($content, $end) + strlen($end) - strpos($content, $start))
            : $content . ($content === '' ? '' : "\n\n") . $block . "\n";
        File::put($cursorrules, $content);

        // Counted as configured only when its MCP entry was written, as for Claude Code.
        return $written === 'written';
    }

    protected function configureCline(string $projectPath): bool
    {
        $this->line('Open Cline → MCP Servers → Configure MCP Servers and add the stdio configuration from Tools → MCP → Connect. No VS Code settings were changed.');

        return false;
    }

    /**
     * Adds or updates the stdio entry named statamic. An existing entry keeps
     * everything but its command, args and stdio profile (extra env such as
     * STATAMIC_MCP_STDIO_TOKEN stays); an HTTP entry (url) is left alone. The
     * first version of the file is kept as a .pre-mcp-v4 backup, and the new
     * one replaces it atomically.
     *
     * @return 'written'|'unchanged'|'failed'
     */
    private function writeClientConfig(string $path, string $projectPath): string
    {
        try {
            $before = File::exists($path) ? File::get($path) : null;
            $config = $before !== null ? json_decode($before, flags: JSON_THROW_ON_ERROR) : new \stdClass;
            if (! $config instanceof \stdClass || (property_exists($config, 'mcpServers') && ! $config->mcpServers instanceof \stdClass)
                || (isset($config->mcpServers->statamic) && ! $config->mcpServers->statamic instanceof \stdClass)
                || (isset($config->mcpServers->statamic->env) && ! $config->mcpServers->statamic->env instanceof \stdClass && $config->mcpServers->statamic->env !== [])) {
                throw new \UnexpectedValueException;
            }
        } catch (\JsonException|\UnexpectedValueException) {
            $this->warn("Invalid JSON object in {$path}. It was not changed.");

            return 'failed';
        }
        $entry = $config->mcpServers->statamic ?? null;
        if ($entry instanceof \stdClass && property_exists($entry, 'url')) {
            $this->line("ℹ️  The statamic server in {$path} connects over HTTP (url); it was left unchanged.");

            return 'unchanged';
        }
        if ($entry !== null && ! $this->option('force')
            && ! $this->confirm("Statamic MCP configuration exists in {$path}. Update its command and stdio profile?")) {
            return 'unchanged';
        }
        $config->mcpServers ??= new \stdClass;
        $entry ??= new \stdClass;
        $entry->command = 'php';
        $entry->args = [$projectPath . '/artisan', 'mcp:start', 'statamic'];
        $entry->env = isset($entry->env) && $entry->env instanceof \stdClass ? $entry->env : new \stdClass;
        $entry->env->STATAMIC_MCP_STDIO_PROFILE = $this->stdioProfile;
        $config->mcpServers->statamic = $entry;
        $after = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if ($after === $before) {
            return 'unchanged';
        }

        $temporary = null;
        try {
            if ($before !== null && ! File::exists($path . '.pre-mcp-v4')) {
                // Exclusive: an earlier backup holds the oldest original and is never replaced.
                $backup = fopen($path . '.pre-mcp-v4', 'x');
                if ($backup === false) {
                    throw new \RuntimeException;
                }
                try {
                    if (! chmod($path . '.pre-mcp-v4', 0600) || fwrite($backup, $before) !== strlen($before) || ! fflush($backup)) {
                        throw new \RuntimeException;
                    }
                } finally {
                    fclose($backup);
                }
            }
            File::ensureDirectoryExists(dirname($path));
            $target = realpath($path) ?: $path;
            $temporary = tempnam(dirname($target), basename($target));
            $mode = $before !== null ? fileperms($target) & 0777 : 0666 & ~umask();
            if ($temporary === false || ! chmod($temporary, $mode) || file_put_contents($temporary, $after) !== strlen($after) || ! rename($temporary, $target)) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
            $this->warn("{$path} could not be written safely. It was not changed; check permissions and any .pre-mcp-v4 backup.");

            return 'failed';
        }

        return 'written';
    }

    protected function createMcpGuidelines()
    {
        $this->info('📝 Creating MCP guidelines...');

        $aiDir = base_path('.ai');
        if (! File::exists($aiDir)) {
            File::makeDirectory($aiDir);
        }

        $guidelinesDir = $aiDir . '/guidelines';
        if (! File::exists($guidelinesDir)) {
            File::makeDirectory($guidelinesDir);
        }

        $guidelinesPath = $guidelinesDir . '/statamic-mcp.md';

        if (File::exists($guidelinesPath) && ! $this->option('force')) {
            if (! $this->confirm('MCP guidelines already exist. Overwrite?')) {
                $this->info('⏭️  Skipping guidelines creation.');

                return;
            }
        }

        $guidelines = $this->getStatamicMcpGuidelines();
        File::put($guidelinesPath, $guidelines);

        $this->guidelinesWritten = true;
        $this->info('✅ MCP guidelines created successfully.');
        $this->newLine();
    }

    protected function showCompletionMessage()
    {
        $this->info('🎉 Statamic MCP Server is ready!');
        $this->newLine();

        $this->info('📚 What this run did:');
        $this->line($this->configPublished
            ? '  • Published MCP server configuration'
            : '  • Kept your existing MCP server configuration (config/statamic/mcp.php)');
        if ($this->migrationsRan) {
            $this->line('  • Ran database migrations (MCP storage)');
        } elseif ($this->requiresDatabaseMigrations()) {
            $this->line('  • Skipped database migrations (--skip-migrations); run php artisan migrate --force before using MCP');
        } else {
            $this->line('  • Using file-based storage (no database required)');
        }
        $this->line($this->clientsConfigured > 0
            ? "  • Wrote MCP client configuration for {$this->clientsConfigured} AI assistant(s)"
            : '  • Changed no AI assistant configuration');
        $this->line($this->guidelinesWritten
            ? '  • Wrote MCP guidelines (.ai/guidelines/statamic-mcp.md)'
            : '  • Kept the existing MCP guidelines');
        $this->newLine();

        $this->info('🔑 API Token Setup:');
        $this->line('  1. Visit the MCP dashboard in your Statamic CP (Tools → MCP)');
        $this->line('  2. Create a new API token with the scopes your agent needs');
        $this->line('  3. Copy the token — it will only be shown once');
        $this->line($this->httpProfile !== null
            ? "  4. Web MCP uses the {$this->httpProfile} profile (STATAMIC_MCP_HTTP_PROFILE)"
            : '  4. For web MCP: set STATAMIC_MCP_WEB_ENABLED=true and STATAMIC_MCP_HTTP_PROFILE (read_only, editor or operator) in .env');
        $this->newLine();

        $this->info('🚀 Next Steps:');
        $this->line('  1. Restart your AI assistant (Claude Code, Cursor, etc.)');
        $this->line('  2. Test the MCP connection: STATAMIC_MCP_STDIO_PROFILE=' . $this->stdioProfile . ' php artisan mcp:start statamic');
        $this->line('  3. Verify MCP registration: claude mcp list');
        $this->line('  4. Ask your AI: "What Statamic MCP tools are available?"');
        $this->newLine();

        $this->info('Available MCP tools:');
        $this->line('  • statamic-discover describes available tools, actions and schemas.');
        $this->line('  • Domain routers expose separate -read and -write/-admin tools.');
        $this->line('  • Your installation profile and token scopes determine which tools are available.');
        $this->newLine();

        $this->info('📋 Manual Configuration:');
        $this->line('  • See docs/quickstart.md for setup and UPGRADE.md for v4 migration');
        $this->line('  • Visit Statamic CP → Tools → MCP for token management');
        $this->newLine();

        $this->info('Happy coding with AI assistance! 🤖✨');
    }

    protected function getCursorRulesContent(string $projectPath): string
    {
        return $this->getStatamicMcpGuidelines();
    }

    protected function getStatamicMcpGuidelines(): string
    {
        return <<<'MARKDOWN'
# Statamic MCP v4

Domain routers share an action parameter. Read tools end in `-read`; content writes end in `-write`, and administrative writes in `-admin`. `statamic-discover` describes available tools and accepts `tool_name` for a tool's live input/output schema. Availability depends on the installation profile and the caller's permissions.

Read the collection blueprint with `statamic-blueprints-read` before composing field values; its `_format_spec` describes this site's wire formats. Read the record before editing and send its `version` as `expected_version`. Use `limit` and the returned `next_cursor` for lists; use `fields` projections or blueprint `field` paths for large records.

Writes require the person's requested change and the appropriate scopes. `entries:write` does not grant publish or delete. `*` is expanded at consent, not stored as a wildcard. On `APPROVAL_REQUIRED`, present the Control Panel approval link and wait; do not attempt to approve it yourself. On `OUTCOME_UNKNOWN`, reconcile the record rather than retrying a write with a new idempotency key.

The workflow prompts `write_entry`, `translate_entry`, `edit_page_builder` and `model_content` prepare authorized context without writing. Blueprints and fieldsets share `statamic-blueprints-read` and `statamic-blueprints-admin`; inspect their current schema before applying a proposed model.

HTTP uses scoped Bearer tokens or OAuth. Local `php artisan mcp:start statamic` needs an explicitly configured stdio profile. Client auto-approval rules do not replace server-side authorization. See UPGRADE.md before changing those rules.
MARKDOWN;
    }

    protected function getHomeDirectory(): string
    {
        return $_SERVER['HOME'] ?? $_SERVER['USERPROFILE'] ?? '';
    }
}
