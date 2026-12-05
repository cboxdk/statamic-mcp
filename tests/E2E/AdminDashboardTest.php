<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\E2E;

use Cboxdk\StatamicMcp\Auth\TokenService;
use Cboxdk\StatamicMcp\Mcp\ExtraTools;
use Cboxdk\StatamicMcp\Mcp\Servers\StatamicMcpServer;
use Cboxdk\StatamicMcp\Storage\Audit\AuditStatus;
use Cboxdk\StatamicMcp\Tests\Concerns\CreatesAuthenticatedUser;
use Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools\SystemScopedExtraRouter;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class AdminDashboardTest extends TestCase
{
    use CreatesAuthenticatedUser;

    public function test_super_admin_can_access_admin_dashboard(): void
    {
        $this->actingAsAdmin()
            ->get(cp_route('statamic-mcp.admin'))
            ->assertOk();
    }

    public function test_cp_routes_exist_only_under_the_mcp_prefix(): void
    {
        // Statamic registers an addon's routes/cp.php by convention; the
        // package registers it itself under mcp/, so it must not exist twice.
        $this->assertTrue(Route::has('statamic.cp.statamic-mcp.admin'));
        $this->assertFalse(Route::has('statamic.cp.admin'));
        $this->assertFalse(Route::has('statamic.cp.tokens.store'));

        $this->actingAsAdmin()->get(cp_route('index') . '/admin')->assertNotFound();
    }

    public function test_numbers_from_a_published_config_may_be_strings(): void
    {
        // A config published before v4 read these straight from env(), which
        // yields strings; the admin page answered 500 on the rate limit.
        config([
            'statamic.mcp.rate_limit.max_attempts' => '90',
            'statamic.mcp.security.max_token_lifetime_days' => '30',
            'statamic.mcp.security.tool_timeout_seconds' => '20',
        ]);

        $this->actingAsAdmin()
            ->get(cp_route('statamic-mcp.admin'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('systemStats.rate_limit_max', 90));

        $this->get(cp_route('statamic-mcp.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('maxTokenLifetimeDays', 30));
    }

    public function test_only_the_owner_is_offered_regenerate(): void
    {
        $this->actingAsAdmin();
        app(TokenService::class)->createToken((string) auth()->id(), 'Mine', ['entries:read']);
        app(TokenService::class)->createToken('someone-else', 'Theirs', ['entries:read']);

        $this->get(cp_route('statamic-mcp.admin'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('allTokens', fn ($tokens) => collect($tokens)->pluck('is_own', 'name')->sortKeys()->all() === ['Mine' => true, 'Theirs' => false]));
    }

    public function test_revoking_other_users_tokens_is_offered_only_with_the_permission(): void
    {
        Role::make('mcp_manager')->permissions(['access cp', 'view mcp dashboard', 'manage all mcp tokens', 'revoke mcp tokens'])->save();
        $this->actingAs(tap(User::make()->email('manager@test.com')->assignRole('mcp_manager'))->save());

        $this->get(cp_route('statamic-mcp.admin'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRevoke', true)->where('canRevokeOthers', false));

        Role::find('mcp_manager')->addPermission('revoke all mcp tokens')->save();

        $this->get(cp_route('statamic-mcp.admin'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRevokeOthers', true));
    }

    public function test_revoke_all_without_revoke_is_not_offered_delete_on_other_users_tokens(): void
    {
        // The token API checks "revoke mcp tokens" before "revoke all mcp tokens",
        // so the second alone gets a 403; the page must not offer what fails.
        Role::make('mcp_manager')->permissions(['access cp', 'view mcp dashboard', 'manage all mcp tokens', 'revoke all mcp tokens'])->save();
        $this->actingAs(tap(User::make()->email('manager@test.com')->assignRole('mcp_manager'))->save());
        $theirs = app(TokenService::class)->createToken('someone-else', 'Theirs', ['entries:read'])['model'];

        $this->get(cp_route('statamic-mcp.admin'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRevoke', false)->where('canRevokeOthers', false));
        $this->deleteJson(cp_route('statamic-mcp.tokens.destroy', $theirs->id))->assertForbidden();
    }

    public function test_regular_user_is_denied_admin_dashboard(): void
    {
        $response = $this->actingAsUser()
            ->get(cp_route('statamic-mcp.admin'));

        // Statamic may return 403 or redirect unauthorized users
        $this->assertTrue(
            in_array($response->getStatusCode(), [302, 403], true),
            "Expected 302 or 403, got {$response->getStatusCode()}"
        );
    }

    public function test_unauthenticated_user_is_redirected_from_admin(): void
    {
        $this->get(cp_route('statamic-mcp.admin'))
            ->assertRedirect();
    }

    public function test_admin_dashboard_props_include_admin_data(): void
    {
        $response = $this->actingAsAdmin()
            ->get(cp_route('statamic-mcp.admin'))
            ->assertOk();

        // @phpstan-ignore-next-line (assertInertia is a TestResponse macro registered by Inertia)
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('allTokens')
            ->has('availableUsers')
            ->has('systemStats')
        );
    }

    public function test_the_activity_tool_filter_offers_the_names_calls_are_recorded_under(): void
    {
        // The audit log records the facet a client called, so the filter must offer those.
        $this->actingAsAdmin()
            ->get(cp_route('statamic-mcp.admin'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('availableTools', fn ($tools) => collect($tools)->contains('statamic-entries-read')
                && collect($tools)->contains('statamic-entries-write')
                && collect($tools)->contains('statamic-discover')
                && ! collect($tools)->contains('statamic-entries')));
    }

    public function test_a_broken_extra_tool_does_not_take_the_admin_page_down(): void
    {
        ExtraTools::register(SystemScopedExtraRouter::class);
        $this->app->bind(SystemScopedExtraRouter::class, fn () => throw new \RuntimeException('broken extra tool'));

        try {
            $this->actingAsAdmin()
                ->get(cp_route('statamic-mcp.admin'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('availableTools', fn ($tools) => collect($tools)->contains('statamic-entries-read')));
        } finally {
            ExtraTools::flush();
        }
    }

    public function test_both_activity_panels_offer_every_status_audit_records_are_written_with(): void
    {
        $statuses = array_map(fn (AuditStatus $status): string => $status->value, AuditStatus::cases());

        $this->actingAsAdmin();
        foreach (['statamic-mcp.admin', 'statamic-mcp.dashboard'] as $route) {
            $this->get(cp_route($route))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('auditStatuses', fn ($options) => collect($options)->pluck('value')->all() === $statuses
                    && collect($options)->every(fn ($option) => $option['label'] !== '' && $option['color'] !== '')));
        }
    }

    public function test_the_tool_count_is_what_clients_are_offered(): void
    {
        // Routers count as their read and write tools, as clients list them.
        $this->actingAsAdmin()
            ->get(cp_route('statamic-mcp.admin'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('systemStats.tool_count', count(StatamicMcpServer::presentedTools())));

        config(['statamic.mcp.tools.entries.enabled' => false]);
        $this->get(cp_route('statamic-mcp.admin'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('systemStats.tool_count', count(StatamicMcpServer::presentedTools()) - 2));
    }
}
