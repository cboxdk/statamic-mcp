<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature\OAuth;

use Cboxdk\StatamicMcp\OAuth\Contracts\OAuthDriver;
use Cboxdk\StatamicMcp\OAuth\OAuthClient;
use Cboxdk\StatamicMcp\OAuth\ScopeChallenge;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Testing\TestResponse;
use Statamic\Facades\User;

/**
 * The consent screen must show where the code is delivered and resist framing,
 * so a victim cannot be tricked into approving a grant to an attacker's host.
 */
class ConsentScreenDisclosureTest extends TestCase
{
    private const CODE_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private OAuthClient $client;

    private string $redirectUri = 'https://desk.example.com/callback';

    protected function setUp(): void
    {
        parent::setUp();
        config(['statamic.editions.pro' => true]);

        $user = User::make()->id('user-1')->email('user@example.com')->makeSuper();
        $user->save();
        $this->actingAs($user, 'web');

        /** @var OAuthDriver $driver */
        $driver = $this->app->make(OAuthDriver::class);
        $this->client = $driver->registerClient('Desk client', [$this->redirectUri]);
    }

    private function authorize(?string $scope = 'entries:read'): TestResponse
    {
        $cpRoute = trim((string) config('statamic.cp.route', 'cp'), '/');

        return $this->get("/{$cpRoute}/mcp/oauth/authorize?" . http_build_query([
            'response_type' => 'code',
            'resource' => 'http://localhost/mcp/statamic',
            'client_id' => $this->client->clientId,
            'redirect_uri' => $this->redirectUri,
            'code_challenge' => self::CODE_CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'st',
            'scope' => $scope,
        ]));
    }

    public function test_it_shows_the_redirect_host_and_marks_a_dcr_client_unverified(): void
    {
        $response = $this->authorize()->assertOk();

        $response->assertSee('desk.example.com');
        $this->assertFalse($response->viewData('page')['props']['client']['verified']);
    }

    public function test_a_client_asking_for_no_scope_is_offered_the_shipped_read_defaults_including_forms(): void
    {
        $props = $this->authorize(null)->assertOk()->viewData('page')['props'];

        $this->assertContains('forms:read', $props['defaultScopes']);
        $this->assertContains('entries:read', $props['defaultScopes']);
    }

    public function test_delete_and_admin_require_a_choice_even_for_wildcard_and_configured_defaults(): void
    {
        config(['statamic.mcp.oauth.default_scopes' => ['entries:read', 'entries:delete', 'users:admin']]);
        foreach (['*', 'entries:read entries:delete users:admin'] as $scope) {
            $props = $this->authorize($scope)->assertOk()->viewData('page')['props'];
            $this->assertContains('entries:read', $props['defaultScopes']);
            $this->assertNotContains('entries:delete', $props['defaultScopes']);
            $this->assertNotContains('users:admin', $props['defaultScopes']);
            $this->assertContains('users:admin', array_column($props['scopes'], 'value'));
            $this->assertSame('user@example.com', $props['userName']);
        }
    }

    public function test_a_client_requesting_the_advertised_scopes_is_offered_writes_but_preselected_reads(): void
    {
        $props = $this->authorize(implode(' ', ScopeChallenge::initialScopes()))->assertOk()->viewData('page')['props'];

        $offered = array_column($props['scopes'], 'value');
        $this->assertContains('entries:write', $offered);
        $this->assertContains('entries:delete', $offered);
        $this->assertContains('entries:read', $props['defaultScopes']);
        $this->assertNotContains('entries:write', $props['defaultScopes']);
        $this->assertNotContains('entries:delete', $props['defaultScopes']);
    }

    public function test_the_consent_screen_cannot_be_framed(): void
    {
        $response = $this->authorize()->assertOk();

        $response->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }
}
