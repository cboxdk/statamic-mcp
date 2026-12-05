<?php

declare(strict_types=1);

use Carbon\Carbon;
use Cboxdk\StatamicMcp\Auth\McpToken;
use Cboxdk\StatamicMcp\Mcp\ExtraTools;
use Cboxdk\StatamicMcp\Mcp\Servers\StatamicMcpServer;
use Cboxdk\StatamicMcp\Mcp\Tools\System\DiscoveryTool;
use Cboxdk\StatamicMcp\Storage\Tokens\McpTokenData;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\BrokenKeywordsExtraRouter;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\KeywordedExtraRouter;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\PermissionedExtraRouter;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\SystemScopedExtraRouter;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\UnscopedExtraRouter;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\V3ShapedRouter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    ExtraTools::flush();
    config()->set('statamic.mcp.extra_tools', []);

    $this->app->bind(Transport::class, fn () => Mockery::mock(Transport::class)->shouldIgnoreMissing());
});

afterEach(function () {
    ExtraTools::flush();
    request()->headers->remove('X-MCP-Remote');
    request()->attributes->remove('mcp_token');
});

/**
 * Names of the tools a client is offered at connect time, and of those behind search_tools.
 *
 * @return array{listed: list<string>, searchable: list<string>}
 */
function extraToolsCatalog(): array
{
    /** @var array<int|string, class-string<Tool>|array<int, class-string<Tool>>> $tools */
    $tools = (new ReflectionProperty(ServerContext::class, 'tools'))->getValue(app(StatamicMcpServer::class)->createContext());

    $searchable = $tools[ToolSearch::class] ?? [];
    unset($tools[ToolSearch::class]);

    $name = fn (string|Tool $tool): string => (is_string($tool) ? app($tool) : $tool)->name();

    return [
        'listed' => array_values(array_map($name, $tools)),
        'searchable' => array_values(array_map($name, $searchable)),
    ];
}

/**
 * @param  list<string>  $scopes
 */
function extraToolsToken(array $scopes): McpTokenData
{
    $model = McpToken::create([
        'user_id' => 'test-user-id',
        'name' => 'Extra tools test token',
        'token' => hash('sha256', 'extra-' . bin2hex(random_bytes(8))),
        'scopes' => $scopes,
    ]);

    return new McpTokenData(
        id: $model->id,
        userId: $model->user_id,
        name: $model->name,
        tokenHash: $model->token,
        scopes: $model->scopes,
        lastUsedAt: null,
        expiresAt: null,
        createdAt: Carbon::instance($model->created_at),
        updatedAt: null,
    );
}

/**
 * Call a router as a web client holding a token with the given scopes.
 *
 * @param  class-string<Tool>  $class
 * @param  list<string>  $scopes
 * @param  list<string>|null  $permissions  the user's permissions; null for a super admin
 *
 * @return array<string, mixed>
 */
function callAsWebClient(string $class, array $scopes, ?array $permissions = null): array
{
    test()->loadMigrationsFrom(__DIR__ . '/../../database/migrations/tokens');
    config()->set('statamic.mcp.web.enabled', true);
    request()->headers->set('X-MCP-Remote', 'true');

    $user = User::make()->email('extra-tools-' . bin2hex(random_bytes(4)) . '@example.com');

    if ($permissions === null) {
        $user->makeSuper();
    } else {
        $role = 'role-' . bin2hex(random_bytes(4));
        Role::make()->handle($role)->title('Role')->permissions(['access cp', ...$permissions])->save();
        $user->assignRole($role);
    }

    $user->save();
    test()->actingAs($user);

    request()->attributes->set('mcp_token', extraToolsToken($scopes));

    return app($class)->execute(['action' => 'get']);
}

it('serves a registered tool through search_tools when the split catalog is on', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    $catalog = extraToolsCatalog();

    expect($catalog['searchable'])->toContain('fixture-site-health-read')
        ->and($catalog['listed'])->not->toContain('fixture-site-health-read');
});

it('lists a registered tool at connect time when it is not searchable', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class, searchable: false);

    $catalog = extraToolsCatalog();

    expect($catalog['listed'])->toContain('fixture-site-health-read')
        ->and($catalog['searchable'])->not->toContain('fixture-site-health-read');
});

it('reads extra tools from config', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    config()->set('statamic.mcp.extra_tools', [
        UnscopedExtraRouter::class,
        ['class' => SystemScopedExtraRouter::class, 'searchable' => false],
    ]);

    $catalog = extraToolsCatalog();

    expect($catalog['searchable'])->toContain('fixture-site-health-read')
        ->and($catalog['listed'])->toContain('fixture-system-health-read');
});

it('lists every tool directly when the searchable catalog is off', function () {
    config()->set('statamic.mcp.catalog.searchable', false);
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    expect(extraToolsCatalog()['listed'])->toContain('fixture-site-health-read');
});

it('keeps the flat tool list complete', function () {
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    $tools = (new ReflectionProperty(StatamicMcpServer::class, 'tools'))->getValue(app(StatamicMcpServer::class));

    expect($tools)->toContain(UnscopedExtraRouter::class)
        ->and($tools)->toContain(...StatamicMcpServer::CORE_TOOLS);
});

it('does not advertise extension names in universal instructions', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    expect(app(StatamicMcpServer::class)->createContext()->instructions)->not->toContain('fixture-site-health-read');
});

it('tells the discovery tool about a listed extra tool', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class, searchable: false);

    $result = app(DiscoveryTool::class)->execute([]);
    $names = array_keys($result['data']['discovery']['available_tools']);

    expect($names)->toContain('fixture-site-health-read');
});

/**
 * The tools statamic-system-discover recommends for an intent, in order.
 *
 * @return list<array{tool: string, reason: string, access: string}>
 */
function discoverRecommends(string $intent): array
{
    /** @var array{success: bool, data: array{discovery: array{recommended_tools: list<array{tool: string, reason: string, access: string}>}}} $result */
    $result = app(DiscoveryTool::class)->execute(['intent' => $intent]);

    return $result['data']['discovery']['recommended_tools'];
}

it('recommends an extra tool for an intent that matches its keywords', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class);

    $recommended = discoverRecommends('Change the SEO title and meta description of a page');

    expect($recommended[0])->toBe([
        'tool' => 'fixture-seo-read',
        'reason' => 'Fixture: a page\'s SEO title and meta description.',
        'access' => 'via_execute_tools',
    ]);
});

it('ranks an extra tool by how many of its keywords the intent contains', function () {
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class);

    // "page" is one point for statamic-entries and "seo" one for statamic-globals;
    // "seo" and "canonical" (declared in capitals) are two for the extra tool.
    $tools = array_column(discoverRecommends('fix the seo canonical of a page'), 'tool');

    expect($tools[0])->toBe('fixture-seo-read')
        ->and($tools)->toContain('statamic-entries-read', 'statamic-globals-read');

    // One point each: the built-in routers keep their place ahead of a tie.
    $tied = array_column(discoverRecommends('seo of a page'), 'tool');

    expect($tied)->toBe(['statamic-entries-read', 'statamic-globals-read', 'fixture-seo-read']);
});

it('says an extra tool listed at connect time is in the catalog', function () {
    config()->set('statamic.mcp.catalog.searchable', true);
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class, searchable: false);

    expect(discoverRecommends('seo canonical')[0])->toMatchArray(['tool' => 'fixture-seo-read', 'access' => 'listed_in_catalog']);
});

it('never recommends an extra tool that is switched off', function () {
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class);
    config()->set('statamic.mcp.tools.fixture-seo.enabled', false);

    expect(array_column(discoverRecommends('seo canonical'), 'tool'))->not->toContain('fixture-seo-read');
});

it('recommends no extra tool that declares no keywords', function () {
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    expect(array_column(discoverRecommends('fixture site health get'), 'tool'))->not->toContain('fixture-site-health-read');
});

it('ignores a blank keyword', function () {
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class);

    expect(array_column(discoverRecommends('manage blog entries'), 'tool'))->not->toContain('fixture-seo-read');
});

it('leaves out an extra tool whose keywords throw, and keeps recommending the rest', function () {
    StatamicMcpServer::registerTool(BrokenKeywordsExtraRouter::class);
    StatamicMcpServer::registerTool(KeywordedExtraRouter::class);

    $tools = array_column(discoverRecommends('fix the seo canonical of a page'), 'tool');

    expect($tools[0])->toBe('fixture-seo-read')
        ->and($tools)->toContain('statamic-entries-read');
});

it('gives the whole description as the reason when it has no sentence end', function () {
    $router = new class extends UnscopedExtraRouter
    {
        public function description(): string
        {
            return 'Report the site health';
        }
    };

    expect($router->discoveryReason())->toBe('Report the site health')
        ->and($router->discoveryKeywords())->toBe([]);
});

it('refuses a class that is not a router', function (string $class) {
    StatamicMcpServer::registerTool($class);
})->with([
    'not a class' => 'App\\Mcp\\DoesNotExist',
    'a plain tool' => DiscoveryTool::class,
])->throws(InvalidArgumentException::class);

it('refuses a config entry that is not a router', function () {
    config()->set('statamic.mcp.extra_tools', [DiscoveryTool::class]);

    ExtraTools::all();
})->throws(InvalidArgumentException::class);

it('refuses a v3-shaped router with a reason instead of a fatal error at boot', function () {
    // A protected getActions() clashing with a public parent method is a
    // compile-time fatal nothing can catch, so load the class in a child first.
    $load = new Process([PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo class_exists(' . var_export(V3ShapedRouter::class, true) . ') ? "loaded" : "missing";'],
        dirname(__DIR__, 2));
    $load->run();
    expect(trim($load->getOutput()))->toBe('loaded', $load->getErrorOutput() . $load->getOutput());

    expect(fn () => StatamicMcpServer::registerTool(V3ShapedRouter::class))
        ->toThrow(InvalidArgumentException::class, 'actions()');

    config()->set('statamic.mcp.extra_tools', [V3ShapedRouter::class]);
    expect(fn () => ExtraTools::all())->toThrow(InvalidArgumentException::class, 'RouterAction');

    expect(fn () => app(V3ShapedRouter::class)->declaredActions())
        ->toThrow(LogicException::class, V3ShapedRouter::class);
});

it('refuses every token for an extra tool whose domain has no scope', function () {
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    $denied = callAsWebClient(UnscopedExtraRouter::class, ['system:read', 'entries:read']);

    expect($denied['success'])->toBeFalse()
        ->and(json_encode($denied['errors']))->toContain('declares no token scope');

    // A v3 full-access token reached it; v4 has no wildcard.
    expect(callAsWebClient(UnscopedExtraRouter::class, ['*'])['success'])->toBeFalse();
});

it('gates an extra tool in a known domain by that domain\'s scope', function () {
    StatamicMcpServer::registerTool(SystemScopedExtraRouter::class);

    expect(callAsWebClient(SystemScopedExtraRouter::class, ['entries:read'])['success'])->toBeFalse()
        ->and(callAsWebClient(SystemScopedExtraRouter::class, ['system:read'])['success'])->toBeTrue();
});

it('keeps an extra tool that names no permission to super admins', function () {
    StatamicMcpServer::registerTool(SystemScopedExtraRouter::class);

    $denied = callAsWebClient(SystemScopedExtraRouter::class, ['system:read'], ['access utilities']);

    expect($denied['success'])->toBeFalse()
        ->and(json_encode($denied['errors']))->toContain('Permission denied');
});

it('lets a user through once the extra tool names the permission it needs', function () {
    StatamicMcpServer::registerTool(PermissionedExtraRouter::class);

    expect(callAsWebClient(PermissionedExtraRouter::class, ['system:read'], ['access utilities'])['success'])->toBeTrue()
        ->and(callAsWebClient(PermissionedExtraRouter::class, ['system:read'], [])['success'])->toBeFalse();
});

it('describes an extra tool in statamic-discover', function () {
    StatamicMcpServer::registerTool(UnscopedExtraRouter::class);

    $result = app(DiscoveryTool::class)->execute(['tool_name' => 'fixture-site-health-read']);

    expect($result['success'])->toBeTrue()
        ->and($result['data']['tool'])->toMatchArray(['domain' => 'site-health', 'actions' => ['get'], 'resource_types' => [], 'provided_by' => 'extension'])
        ->and($result['data']['tool']['arguments'])->toContain('action')->not->toContain('approval_id', 'idempotency_key');
});

it('still fails closed when an extra tool is registered under a non-canonical class name', function (string $spelling) {
    ExtraTools::flush();
    StatamicMcpServer::registerTool($spelling);

    // The unscoped tool's domain has no scope, so the fail-closed rule refuses
    // every token. An entries:read token must still be refused even though the
    // class was registered with a leading backslash or the wrong case.
    $denied = callAsWebClient(UnscopedExtraRouter::class, ['entries:read']);

    expect($denied['success'])->toBeFalse()
        ->and(json_encode($denied['errors']))->toContain('declares no token scope');
})->with([
    'leading backslash' => ['\\' . UnscopedExtraRouter::class],
    'lowercase' => [strtolower(UnscopedExtraRouter::class)],
]);

it('isolates runtime tool registrations between application containers', function () {
    ExtraTools::register(UnscopedExtraRouter::class);
    $original = app();
    $other = new Container;
    $other->instance('config', new Repository);
    try {
        Container::setInstance($other);
        expect(ExtraTools::all())->toBe([]);
        ExtraTools::register(PermissionedExtraRouter::class);
        expect(array_keys(ExtraTools::all()))->toBe([PermissionedExtraRouter::class]);
    } finally {
        Container::setInstance($original);
    }
    expect(array_keys(ExtraTools::all()))->toBe([UnscopedExtraRouter::class]);
});
