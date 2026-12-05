<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp;

use Cboxdk\StatamicMcp\Auth\AuthServiceProvider;
use Cboxdk\StatamicMcp\Auth\ResourcePolicy;
use Cboxdk\StatamicMcp\Console\InstallCommand;
use Cboxdk\StatamicMcp\Console\MigrateStoreCommand;
use Cboxdk\StatamicMcp\Console\PruneAuditCommand;
use Cboxdk\StatamicMcp\Console\PruneExpiredTokensCommand;
use Cboxdk\StatamicMcp\Console\PruneOAuthCommand;
use Cboxdk\StatamicMcp\Contracts\AuditStore;
use Cboxdk\StatamicMcp\Contracts\CollectionTreeEditor;
use Cboxdk\StatamicMcp\Http\Controllers\OAuth\AuthorizeController;
use Cboxdk\StatamicMcp\Http\Middleware\AuthenticateForMcp;
use Cboxdk\StatamicMcp\Http\Middleware\BoundMcpInput;
use Cboxdk\StatamicMcp\Http\Middleware\EnsureSecureTransport;
use Cboxdk\StatamicMcp\Http\Middleware\HandleMcpCors;
use Cboxdk\StatamicMcp\Http\Middleware\RequireMcpPermission;
use Cboxdk\StatamicMcp\Http\Middleware\SetOAuthWwwAuthenticate;
use Cboxdk\StatamicMcp\Http\Middleware\ThrottleMcpCalls;
use Cboxdk\StatamicMcp\Http\Middleware\ValidateMcpOrigin;
use Cboxdk\StatamicMcp\Mcp\Servers\StatamicMcpServer;
use Cboxdk\StatamicMcp\Mcp\Support\StacheRepair;
use Cboxdk\StatamicMcp\OAuth\Cimd\CimdResolver;
use Cboxdk\StatamicMcp\OAuth\Contracts\OAuthDriver;
use Cboxdk\StatamicMcp\OAuth\Drivers\BuiltInOAuthDriver;
use Cboxdk\StatamicMcp\OAuth\Drivers\DatabaseOAuthDriver;
use Cboxdk\StatamicMcp\Storage\Audit\DatabaseAuditStore;
use Cboxdk\StatamicMcp\Storage\Audit\FileAuditStore;
use Cboxdk\StatamicMcp\Storage\Tokens\DatabaseTokenStore;
use Cboxdk\StatamicMcp\Storage\Tokens\McpTokenData;
use Cboxdk\StatamicMcp\Support\McpConfig;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;
use Psr\Log\LoggerInterface;
use Statamic\CP\Navigation\NavItem;
use Statamic\Facades\Addon;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Git;
use Statamic\Facades\Permission;
use Statamic\Http\Middleware\CP\Localize;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;

class ServiceProvider extends AddonServiceProvider
{
    /**
     * laravel/mcp's own default for mcp.tool_search.max_output_bytes.
     *
     * Used to tell an untouched default apart from a value an operator chose,
     * since the key is always present in the published config.
     */
    private const LIBRARY_DEFAULT_OUTPUT_BYTES = 65_536;

    /** @phpstan-ignore property.phpDocType, property.defaultValue (Parent type is list<string> but registerVite() accepts associative arrays) */
    protected $vite = [
        'input' => ['resources/js/addon.js'],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * registerDashboardRoutes() mounts routes/cp.php under mcp/ and only when
     * the dashboard is enabled. Without this, Statamic would also register
     * that file by convention, unprefixed and regardless of the setting. An
     * empty path is the parent's typed way of saying "none".
     */
    protected $routes = ['cp' => ''];

    public function bootAddon(): void
    {
        // Register views for OAuth consent screen
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'statamic-mcp');

        // Register token events with Statamic's Git automation (if enabled)
        if (config('statamic.git.enabled')) {
            Git::listen(Events\McpTokenSaved::class);
            Git::listen(Events\McpTokenDeleted::class);
        }

        $this->alignToolSearchOutputBudget();

        if (Statamic::formsProInstalled()) {
            Integration\FormsPro::register();
        }
        if (Addon::all()->has('statamic/seo-pro')) {
            Integration\SeoPro::register();
        }

        // Writes made through MCP repair the Stache indexes they leave stale.
        Event::listen(StacheRepair::EVENTS,
            fn (object $event) => $this->app->make(StacheRepair::class)->record($event));

        // Only load routes if MCP is available
        if (class_exists('Laravel\Mcp\Facades\Mcp')) {
            $this->registerLocalMcp();

            // Register per-token rate limiter
            RateLimiter::for('mcp', function (Request $request) {
                $maxAttempts = McpConfig::int('rate_limit.max_attempts', 60);

                // Use token ID if available, fall back to IP
                $mcpToken = $request->attributes->get('mcp_token');
                if ($mcpToken instanceof McpTokenData) {
                    return Limit::perMinute($maxAttempts)->by('mcp_token:' . $mcpToken->id);
                }

                return Limit::perMinute($maxAttempts)->by('mcp_ip:' . ($request->ip() ?? 'unknown'));
            });

            // Register web MCP endpoint if enabled
            $this->registerWebMcp();

            // Register OAuth routes (part of MCP stack)
            $this->registerOAuthRoutes();
            $this->registerOAuthAuthorizeRoutes();
        }

        $this->publishes([
            __DIR__ . '/../config/statamic/mcp.php' => config_path('statamic/mcp.php'),
        ], 'statamic-mcp-config');

        // Publish migrations
        $this->publishes([
            __DIR__ . '/../database/migrations/tokens' => database_path('migrations'),
            __DIR__ . '/../database/migrations/audit' => database_path('migrations'),
        ], 'statamic-mcp-migrations');

        // Conditionally load migrations based on configured storage drivers
        $this->loadMigrationsIfDatabaseDriver('statamic.mcp.stores.tokens', DatabaseTokenStore::class, 'tokens');
        $this->loadMigrationsIfDatabaseDriver('statamic.mcp.stores.audit', DatabaseAuditStore::class, 'audit');
        $this->loadMigrationsIfDatabaseDriver('statamic.mcp.oauth.driver', DatabaseOAuthDriver::class, 'oauth');
        $this->loadMigrationsIfDatabaseDriver('statamic.mcp.stores.operations', Actions\Operations\DatabaseOperationStore::class, 'operations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                MigrateStoreCommand::class,
                PruneExpiredTokensCommand::class,
                PruneAuditCommand::class,
                PruneOAuthCommand::class,
                Console\PruneOperationsCommand::class,
                Console\RepairOperationCapacityCommand::class,
                Console\InspectOperationCommand::class,
                Console\DoctorCommand::class,
                Console\MigrateV4Command::class,
                Console\ReconcileOperationCommand::class,
            ]);
        }

        // Resolve descriptions after Statamic selects the Control Panel locale.
        Permission::extend(fn () => $this->registerPermissions());
        $this->registerCpNavigation();
        $this->registerDashboardRoutes();
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        parent::register();

        // Merge config file
        $this->mergeConfigFrom(
            __DIR__ . '/../config/statamic/mcp.php', 'statamic.mcp'
        );

        // Replace laravel/mcp's WWW-Authenticate middleware with our own so the
        // `resource_metadata` pointer is always emitted with a URL we control,
        // instead of depending on route-name resolution which can fall through
        // to a generic fallback in some serving environments.
        $this->app->bind(
            AddWwwAuthenticateHeader::class,
            SetOAuthWwwAuthenticate::class
        );

        // Before TrimStrings / ConvertEmptyStringsToNull: both parse JSON globally.
        $this->callAfterResolving(Kernel::class, function (Kernel $kernel): void {
            if (! $kernel instanceof \Illuminate\Foundation\Http\Kernel) {
                throw new \LogicException('MCP input protection requires the Laravel HTTP kernel.');
            }
            $kernel->prependMiddleware(BoundMcpInput::class);
        });
        $this->app->bind(Support\InputBudget::class, fn (): Support\InputBudget => new Support\InputBudget(
            config()->integer('statamic.mcp.security.max_input_bytes', 16777216),
            config()->integer('statamic.mcp.security.max_input_values', 20000),
            config()->integer('statamic.mcp.security.max_input_depth', 64),
        ));
        $this->app->bind(Actions\SchemaValidator::class, fn (): Actions\SchemaValidator => new Actions\SchemaValidator(
            $this->app->make(Support\InputBudget::class),
            config()->integer('statamic.mcp.security.max_input_bytes', 16777216),
        ));
        $this->app->bind(Support\WireInputBudget::class, function (): Support\WireInputBudget {
            $values = config()->integer('statamic.mcp.security.max_input_values', 20000);
            $depth = config()->integer('statamic.mcp.security.max_input_depth', 64);
            if ($values < 1 || $values > 1000000 || $depth < 1 || $depth > 256) {
                throw new \LogicException('Invalid MCP input value or nesting budget.');
            }

            return new Support\WireInputBudget(
                config()->integer('statamic.mcp.security.max_input_bytes', 16777216), $values * 2 + 32, $depth + 8,
            );
        });

        // Register audit store from configured driver
        $this->app->singleton(AuditStore::class, function (Application $app): AuditStore {
            /** @var class-string<AuditStore> $driver */
            $driver = config('statamic.mcp.stores.audit', FileAuditStore::class);

            /** @var AuditStore $store */
            $store = $app->make($driver);

            return $store;
        });

        // Register OAuth driver
        $this->app->singleton(OAuthDriver::class, function (Application $app): OAuthDriver {
            /** @var class-string<OAuthDriver>|null $driver */
            $driver = config('statamic.mcp.oauth.driver');

            if (is_string($driver) && class_exists($driver)) {
                /** @var OAuthDriver $instance */
                $instance = $app->make($driver);

                return $instance;
            }

            /** @var OAuthDriver $instance */
            $instance = $app->make(BuiltInOAuthDriver::class);

            return $instance;
        });

        $this->app->bind(Actions\Operations\FileOperationStore::class, function (): Actions\Operations\FileOperationStore {
            if (config('statamic.mcp.operations.multi_node', false)) {
                throw new \LogicException('Multi-node MCP operations require shared database storage.');
            }

            return new Actions\Operations\FileOperationStore(
                config()->string('statamic.mcp.storage.operations_path', storage_path('statamic-mcp/operations')),
                config()->integer('statamic.mcp.operations.max_records', 256),
            );
        });
        $this->app->bind(Actions\Operations\DatabaseOperationStore::class, fn (): Actions\Operations\DatabaseOperationStore => new Actions\Operations\DatabaseOperationStore(
            $this->app->make(DatabaseManager::class)->connection(),
            config()->integer('statamic.mcp.operations.max_records', 256),
        ));
        $this->app->bind(Actions\Contracts\OperationStore::class, function (): Actions\Contracts\OperationStore {
            $driver = config()->string('statamic.mcp.stores.operations', Actions\Operations\FileOperationStore::class);
            if (! is_subclass_of($driver, Actions\Contracts\OperationStore::class)) {
                throw new \LogicException('Invalid operation storage driver.');
            }

            return $this->app->make($driver);
        });
        $this->app->bind(Actions\Operations\OperationCoordinator::class, fn (): Actions\Operations\OperationCoordinator => new Actions\Operations\OperationCoordinator(
            $this->app->make(Actions\Contracts\OperationStore::class), $this->app->make(Encrypter::class),
            config()->integer('statamic.mcp.operations.retry_seconds', 3600),
        ));

        $this->app->bind(Actions\Contracts\Authorizer::class, Authorization\GrantAuthorizer::class);
        $this->app->scoped(Actions\Contracts\ActorScope::class, Authorization\ExecutionActorScope::class);
        $this->app->singleton(Actions\ObserverRegistry::class);
        $this->app->bind(Actions\LifecycleObservers::class, fn (): Actions\LifecycleObservers => Actions\LifecycleObservers::fromRegistry(
            $this->app->make(Actions\ObserverRegistry::class), $this->app, $this->app->make(LoggerInterface::class),
        ));
        $this->app->singleton(Actions\ScopeRegistry::class);
        $this->app->singleton(StacheRepair::class);
        $this->app->singleton(Actions\CapabilityRegistry::class);
        $this->app->singleton(Integration\IntegrationRegistry::class);
        $this->app->booted(function (): void {
            // AddonServiceProvider defers bootAddon to Statamic's booted queue.
            // Append after all provider boot methods have registered their callbacks,
            // but before Statamic drains that queue. Addons can register normally.
            Statamic::booted(function (): void {
                $this->app->make(Integration\IntegrationRegistry::class)->freeze();
                $this->app->make(Actions\CapabilityRegistry::class)->freeze();
                $this->app->make(Actions\ObserverRegistry::class)->freeze();
            });
        });

        // Register CIMD resolver
        $this->app->singleton(CimdResolver::class);

        $this->app->bind(Actions\Operations\IdempotentWrite::class, fn (): Actions\Operations\IdempotentWrite => new Actions\Operations\IdempotentWrite(
            $this->app->make(Actions\Contracts\OperationStore::class), $this->app->make(Encrypter::class),
            config()->integer('statamic.mcp.operations.retry_seconds', 3600),
        ));
        $this->app->bind(Approvals\Approvals::class, fn (): Approvals\Approvals => new Approvals\Approvals(
            $this->app->make(Actions\Contracts\OperationStore::class), $this->app->make(Actions\Operations\OperationCoordinator::class),
            $this->app->make(Actions\Operations\IdempotentWrite::class), $this->app->make(Encrypter::class),
            config()->integer('statamic.mcp.confirmation.ttl', 900),
            $this->app->make(Approvals\ApprovalChannels::class),
        ));
        $this->app->bind(Approvals\ApprovalChannels::class, fn (): Approvals\ApprovalChannels => Approvals\ApprovalChannels::fromConfig($this->app));

        // Register resource policy
        $this->app->singleton(ResourcePolicy::class);

        $this->app->bind(CollectionTreeEditor::class, Support\CollectionTreeEditor::class);

        // Register auth services
        $this->app->register(AuthServiceProvider::class);
    }

    /**
     * Register hierarchical MCP permissions.
     */
    protected function registerPermissions(): void
    {
        Permission::group('mcp', 'MCP', function () {
            Permission::register('view mcp dashboard')
                ->label('statamic-mcp::messages.permissions.view_dashboard')
                ->description(__('statamic-mcp::messages.permissions.view_dashboard_help'));

            Permission::register('manage mcp tokens', function ($permission) {
                $permission
                    ->label('statamic-mcp::messages.permissions.manage_own')
                    ->description(__('statamic-mcp::messages.permissions.manage_own_help'))
                    ->children([
                        Permission::make('create mcp tokens')
                            ->label('statamic-mcp::messages.permissions.create'),
                        Permission::make('revoke mcp tokens')
                            ->label('statamic-mcp::messages.permissions.revoke_own'),
                    ]);
            });

            Permission::register('manage all mcp tokens', function ($permission) {
                $permission
                    ->label('statamic-mcp::messages.permissions.manage_all')
                    ->description(__('statamic-mcp::messages.permissions.manage_all_help'))
                    ->children([
                        Permission::make('view all mcp tokens')
                            ->label('statamic-mcp::messages.permissions.view_all'),
                        Permission::make('revoke all mcp tokens')
                            ->label('statamic-mcp::messages.permissions.revoke_all'),
                    ]);
            });

            Permission::register('view mcp audit log')
                ->label('statamic-mcp::messages.permissions.view_audit')
                ->description(__('statamic-mcp::messages.permissions.view_audit_help'));

            Permission::register('manage mcp settings')
                ->label('statamic-mcp::messages.permissions.manage_settings')
                ->description(__('statamic-mcp::messages.permissions.manage_settings_help'));
        });
    }

    /**
     * Register the MCP navigation item in the Control Panel.
     */
    protected function registerCpNavigation(): void
    {
        /** @var bool $dashboardEnabled */
        $dashboardEnabled = config('statamic.mcp.dashboard.enabled', true);

        if (! $dashboardEnabled) {
            return;
        }

        Nav::extend(function ($nav): void {
            $children = $this->adminNavChildren();
            $nav->tools('MCP')
                ->route('statamic-mcp.dashboard')
                ->icon('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/><circle cx="12" cy="16" r="1"/></svg>')
                ->can('view mcp dashboard')
                ->children($children);
            // Keep the existing preference IDs, which children() derives from
            // the English names, before replacing only their display labels.
            $children[0]->display('statamic-mcp::messages.nav.approvals');
            $children[1]->display('statamic-mcp::messages.nav.admin');
        });
    }

    /**
     * Register Control Panel routes for the MCP dashboard.
     */
    protected function registerDashboardRoutes(): void
    {
        /** @var bool $dashboardEnabled */
        $dashboardEnabled = config('statamic.mcp.dashboard.enabled', true);

        if (! $dashboardEnabled) {
            return;
        }

        Statamic::pushCpRoutes(function (): void {
            Route::prefix('mcp')
                ->name('statamic-mcp.')
                ->group(__DIR__ . '/../routes/cp.php');
        });
    }

    /**
     * Register OAuth discovery and registration routes.
     */
    protected function registerOAuthRoutes(): void
    {
        if (! config('statamic.mcp.oauth.enabled', true)) {
            return;
        }

        $this->loadRoutesFrom(__DIR__ . '/../routes/oauth.php');
    }

    /**
     * Register OAuth authorize routes under the CP prefix.
     *
     * These use `statamic.cp` middleware (session, CSRF, auth guard) but NOT
     * `statamic.cp.authenticated`, so the controller can store the intended URL
     * in the session before redirecting unauthenticated users to login.
     *
     * This is necessary because Statamic's auth middleware throws an exception
     * that bypasses StartSession::storeCurrentUrl(), losing the session fallback
     * for url()->previous(). By handling auth in the controller and returning a
     * normal redirect response, StartSession stores the authorize URL reliably.
     */
    protected function registerOAuthAuthorizeRoutes(): void
    {
        if (! config('statamic.mcp.oauth.enabled', true)) {
            return;
        }

        /** @var string $cpRoute */
        $cpRoute = config('statamic.cp.route', 'cp');

        Route::prefix(trim($cpRoute, '/') . '/mcp')
            ->middleware('statamic.cp')
            ->name('statamic.cp.statamic-mcp.')
            ->group(function (): void {
                // GET: Controller handles auth check itself (no statamic.cp.authenticated)
                Route::get('/oauth/authorize', [AuthorizeController::class, 'show'])
                    // Localize is normally in the authenticated group. Consent
                    // needs the user's locale without that group's login redirect.
                    ->middleware(Localize::class)
                    ->name('oauth.authorize');

                // POST: Requires authenticated user (consent form submission)
                Route::post('/oauth/authorize', [AuthorizeController::class, 'approve'])
                    ->middleware('statamic.cp.authenticated')
                    ->name('oauth.approve');
            });
    }

    /**
     * Give tools reached through execute_tools the same response budget as
     * tools called directly.
     *
     * ToolSearch caps a batch at mcp.tool_search.max_output_bytes — 65,536 by
     * default — which is unrelated to this addon's own
     * security.max_response_size ceiling of 100,000. Worse, it measures each
     * result as {content, structuredContent}, and our tools populate both with
     * the same envelope, so the payload counts roughly twice. A response the
     * addon happily returns on a direct call would come back as
     * OutputLimitExceeded once the tool moved behind the searchable catalog,
     * and raising max_response_size would not help because it is a different
     * key entirely.
     *
     * So the budget is derived: three times the addon's ceiling, which bounds
     * the duplicate and its escaping (see toolSearchOutputBudget()). A batch of
     * several large results can still exceed it, which is the limit doing its
     * job — it reports how many calls completed so the client can retry in
     * smaller batches.
     *
     * An operator who has set max_output_bytes themselves keeps their value;
     * only the library's untouched default is replaced.
     */
    private function alignToolSearchOutputBudget(): void
    {
        $configured = config('mcp.tool_search.max_output_bytes');
        $ceiling = config('statamic.mcp.security.max_response_size', 100000);

        $budget = self::toolSearchOutputBudget(
            is_numeric($configured) ? (int) $configured : null,
            is_numeric($ceiling) ? (int) $ceiling : 100000,
        );

        if ($budget !== null) {
            config(['mcp.tool_search.max_output_bytes' => $budget]);
        }
    }

    /**
     * The budget to apply, or null to leave the configured value alone.
     *
     * Three times the ceiling, not two. ToolSearch measures an entry as
     * {content, structuredContent}: structuredContent is the envelope, and
     * content[0].text is the *same* envelope already serialized, so encoding
     * the entry escapes every quote and backslash in it a second time. Simply
     * doubling looked right and was not — a quote-heavy 84 KB envelope measures
     * 180 KB, a ratio of 2.14, and worse the more structured the content.
     *
     * Escaping can at most double the text copy (one character becomes two), so
     * ceiling + 2 * ceiling bounds a single maximum-size response by
     * construction rather than by measurement. A batch of several large results
     * can still exceed it, which is the limit doing its job.
     *
     * Separated from the config plumbing so the decision can be tested without
     * re-registering the provider.
     */
    public static function toolSearchOutputBudget(?int $configured, int $ceiling): ?int
    {
        if ($configured !== null && $configured !== self::LIBRARY_DEFAULT_OUTPUT_BYTES) {
            return null;
        }

        return $ceiling > 0 ? $ceiling * 3 + 4096 : PHP_INT_MAX;
    }

    /** Local registrar state is not part of Laravel's cached HTTP routes. */
    protected function registerLocalMcp(): void
    {
        require __DIR__ . '/../routes/ai.php';
    }

    /**
     * Register web MCP endpoint if enabled in configuration.
     */
    protected function registerWebMcp(): void
    {
        if (! config('statamic.mcp.web.enabled', false)) {
            return;
        }

        /** @var string $path */
        $path = config('statamic.mcp.web.path', '/mcp/statamic');

        // CORS preflight. Mcp::web() registers GET, DELETE and POST but no
        // OPTIONS, so a preflight 404s before it reaches HandleMcpCors — which
        // meant its preflight branch never ran and no cross-origin browser
        // client could connect, since Authorization alone already triggers one.
        // Deliberately outside the auth stack: a preflight carries no
        // credentials, and answering 401 fails it just as surely as 404 did.
        Route::options($path, fn () => response('', 204))
            ->middleware(HandleMcpCors::class);

        // CORS has to wrap laravel/mcp's own middleware, not sit after it.
        // Mcp::web() attaches ValidateMcpHeaders to the route itself, so a
        // route-level HandleMcpCors would run *after* it and a -32020 rejection
        // would carry no Access-Control-Allow-Origin — the browser would hide
        // the 400 and its explanation behind a generic network error. Group
        // middleware runs before route middleware, which puts CORS outermost.
        Route::middleware(HandleMcpCors::class)->group(function () use ($path): void {
            Mcp::web($path, StatamicMcpServer::class)
                ->middleware([
                    EnsureSecureTransport::class,
                    AuthenticateForMcp::class,
                    // throttle:mcp, counting each call of an execute_tools batch.
                    ThrottleMcpCalls::class . ':mcp',
                    RequireMcpPermission::class,
                ]);
        });

        // laravel/mcp's ValidateOrigin knows only `mcp.allowed_origins`, so it
        // answered 403 to the browser origins this addon is configured to
        // accept. Swap in the subclass that also reads our allowlist, in place
        // so it still runs before header validation and auth. Mcp::web() also
        // registers GET and DELETE on the path, so every route on it is swept.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() !== trim($path, '/')) {
                continue;
            }

            $action = $route->getAction();
            $middleware = is_array($action) ? ($action['middleware'] ?? null) : null;

            if (is_array($action) && is_array($middleware) && in_array(ValidateOrigin::class, $middleware, true)) {
                $route->setAction(array_merge($action, [
                    'middleware' => array_map(
                        fn (mixed $m): mixed => $m === ValidateOrigin::class ? ValidateMcpOrigin::class : $m,
                        $middleware,
                    ),
                ]));
            }
        }
    }

    /**
     * Load migrations if the configured driver uses database storage.
     *
     * @param  class-string  $databaseClass
     */
    private function loadMigrationsIfDatabaseDriver(string $configKey, string $databaseClass, string $migrationPath): void
    {
        $driver = config($configKey);
        if (is_string($driver) && is_a($driver, $databaseClass, true)) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/' . $migrationPath);
        }
    }

    /**
     * The dashboard's child nav items.
     *
     * Statamic's Nav facade is untyped, so the item is narrowed here rather than
     * chained inline where the analyser only sees `mixed`.
     *
     * @return array<int, NavItem>
     */
    private function adminNavChildren(): array
    {
        $approvals = Nav::item('Approvals');
        $approvalsRouted = $approvals->route('statamic-mcp.approvals.index');
        $approvalsItem = $approvalsRouted instanceof NavItem ? $approvalsRouted : $approvals;

        $admin = Nav::item('Admin');

        // NavItem's fluent setters come from FluentlyGetsAndSets and are untyped,
        // so each step is narrowed instead of chained past the analyser.
        $routed = $admin->route('statamic-mcp.admin');

        if (! $routed instanceof NavItem) {
            return [$approvalsItem, $admin];
        }

        $gated = $routed->can('manage all mcp tokens');

        return [$approvalsItem, $gated instanceof NavItem ? $gated : $routed];
    }
}
