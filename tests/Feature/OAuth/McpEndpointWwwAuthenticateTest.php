<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature\OAuth;

use Cboxdk\StatamicMcp\Auth\TokenService;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\User;

class McpEndpointWwwAuthenticateTest extends TestCase
{
    public function test_unauthenticated_mcp_post_returns_401_with_resource_metadata_header(): void
    {
        $response = $this->postJson('/mcp/statamic', [
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'id' => 1,
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $wwwAuth = $response->headers->get('WWW-Authenticate');
        $this->assertIsString($wwwAuth);
        $this->assertStringContainsString(
            'resource_metadata',
            $wwwAuth,
            "Expected WWW-Authenticate header to include 'resource_metadata' pointer, got: {$wwwAuth}"
        );
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/', $wwwAuth);
    }

    public function test_a_refused_bearer_token_is_challenged_as_invalid_token_with_the_right_next_step(): void
    {
        $user = User::make()->email('expired@example.test')->makeSuper();
        $user->save();
        $tokens = app(TokenService::class);
        $send = fn (?string $token) => $this->postJson('/mcp/statamic', ['jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1],
            $token === null ? [] : ['Authorization' => 'Bearer ' . $token])->assertUnauthorized();

        // No credential: a plain challenge, no error code (RFC 6750 §3.1).
        $anonymous = $send(null);
        $this->assertStringNotContainsString('error=', (string) $anonymous->headers->get('WWW-Authenticate'));
        $anonymous->assertJsonPath('hint', 'Create an API token in the Statamic MCP dashboard');

        $unknown = $send('not-a-token');
        $this->assertStringContainsString('error="invalid_token"', (string) $unknown->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('resource_metadata=', (string) $unknown->headers->get('WWW-Authenticate'));
        $unknown->assertJsonPath('error', 'invalid_token');
        $this->assertStringContainsString('authorize the client again', (string) $unknown->json('hint'));

        // An OAuth token not bound to this endpoint: the client must authorize
        // again, it cannot create a dashboard token.
        $oauth = $tokens->createToken((string) $user->id(), 'Client', ['entries:read'], oauthClientId: 'mcp_client', oauthClientName: 'Client')['token'];
        $refused = $send($oauth);
        $this->assertStringContainsString('error="invalid_token"', (string) $refused->headers->get('WWW-Authenticate'));
        $refused->assertJsonPath('hint', 'Authorize the client again through OAuth to get a new access token for this endpoint');

        $expired = $tokens->createToken((string) $user->id(), 'Expired', ['entries:read'], Carbon::now()->subMinute())['token'];
        $send($expired)->assertJsonPath('error', 'invalid_token')
            ->assertJsonPath('hint', 'Create a new API token in the Statamic MCP dashboard');
    }

    public function test_oauth_disabled_returns_401_with_fallback_header(): void
    {
        config()->set('statamic.mcp.oauth.enabled', false);

        $response = $this->postJson('/mcp/statamic', [
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'id' => 1,
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $wwwAuth = $response->headers->get('WWW-Authenticate');
        $this->assertIsString($wwwAuth);
        $this->assertStringNotContainsString('resource_metadata', $wwwAuth);
        $this->assertStringContainsString('Bearer', $wwwAuth);
    }

    public function test_non_mcp_route_401_keeps_its_own_header(): void
    {
        Route::get('/basic-auth-probe', fn () => response('', 401, [
            'WWW-Authenticate' => 'Basic realm="Site"',
        ]));
        // Statamic's catch-all frontend route is registered at boot, so it would match the probe first.
        Route::getRoutes()->getByName('statamic.site')?->fallback();

        $response = $this->get('/basic-auth-probe');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Basic realm="Site"', $response->headers->get('WWW-Authenticate'));
    }
}
