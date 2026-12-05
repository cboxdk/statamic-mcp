<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature\OAuth;

use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;

class RegistrationEndpointTest extends TestCase
{
    public function test_registration_refuses_malformed_authorities_and_credentials(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (['https://<img src=x onerror=alert(1)>/callback', 'https://app.example\\@evil.example/callback', 'https://user:password@example.com/callback', "https://exam\nple.com/callback"] as $uri) {
            $this->postJson('/mcp/oauth/register', ['client_name' => 'Unsafe', 'redirect_uris' => [$uri]])
                ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        }
    }

    public function test_application_type_is_metadata_not_a_redirect_safety_bypass(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (['web', 'native'] as $type) {
            $this->postJson('/mcp/oauth/register', ['client_name' => 'Typed client', 'application_type' => $type, 'redirect_uris' => ['http://localhost:8000/callback']])
                ->assertCreated()->assertJsonPath('application_type', $type);
            $this->postJson('/mcp/oauth/register', ['client_name' => 'Unsafe', 'application_type' => $type, 'redirect_uris' => ['http://example.com/callback']])
                ->assertStatus(400);
        }
        $this->postJson('/mcp/oauth/register', ['client_name' => 'Invalid', 'application_type' => 'other', 'redirect_uris' => ['https://example.com/callback']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_successful_client_registration(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Test MCP Client',
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertCreated();

        $data = $response->json();

        $this->assertArrayHasKey('client_id', $data);
        $this->assertArrayHasKey('client_name', $data);
        $this->assertArrayHasKey('redirect_uris', $data);
        $this->assertArrayHasKey('client_id_issued_at', $data);
        $this->assertSame('Test MCP Client', $data['client_name']);
        $this->assertSame(['https://example.com/callback'], $data['redirect_uris']);
        $this->assertIsInt($data['client_id_issued_at']);
        $this->assertStringStartsWith('mcp_', $data['client_id']);
    }

    public function test_registration_fails_without_client_name(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'invalid_client_metadata',
        ]);
    }

    public function test_registration_fails_with_empty_client_name(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => '',
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'invalid_client_metadata',
        ]);
    }

    public function test_registration_fails_without_redirect_uris(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Test Client',
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'invalid_client_metadata',
        ]);
    }

    public function test_registration_fails_with_empty_redirect_uris(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => [],
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'invalid_client_metadata',
        ]);
    }

    public function test_registration_fails_with_http_non_localhost_redirect_uri(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://example.com/callback'],
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'invalid_request',
        ]);
        $this->assertStringContains('Invalid redirect URI', $response->json('error_description'));
    }

    public function test_registration_allows_http_localhost_redirect_uri(): void
    {
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Local Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertCreated();
        $this->assertSame('Local Client', $response->json('client_name'));
    }

    public function test_token_and_revoke_calls_do_not_use_up_the_registration_budget(): void
    {
        // A plain throttle:N,M keys on domain and IP only, so register, token
        // and revoke shared one bucket and register's 3 per hour went on the
        // token exchange and refresh that follow every registration.
        for ($i = 0; $i < 4; $i++) {
            $this->post('/mcp/oauth/token', ['grant_type' => 'refresh_token'])->assertStatus(400);
            $this->post('/mcp/oauth/revoke', ['token' => 'unknown'])->assertSuccessful();
        }

        for ($i = 1; $i <= 3; $i++) {
            $this->postJson('/mcp/oauth/register', [
                'client_name' => "Client {$i}",
                'redirect_uris' => ["https://example.com/cb{$i}"],
            ])->assertCreated();
        }
        $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Client 4',
            'redirect_uris' => ['https://example.com/cb4'],
        ])->assertTooManyRequests();
    }

    public function test_registration_enforces_per_ip_limit(): void
    {
        config(['statamic.mcp.oauth.max_clients_per_ip' => 2]);

        // First two registrations succeed
        $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Client 1',
            'redirect_uris' => ['https://example.com/cb1'],
        ])->assertCreated();

        $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Client 2',
            'redirect_uris' => ['https://example.com/cb2'],
        ])->assertCreated();

        // Third registration from same IP is rejected
        $response = $this->postJson('/mcp/oauth/register', [
            'client_name' => 'Client 3',
            'redirect_uris' => ['https://example.com/cb3'],
        ]);

        $response->assertStatus(429);
        $response->assertJson([
            'error' => 'too_many_registrations',
        ]);
    }

    /**
     * Assert that a string contains a substring.
     */
    private function assertStringContains(string $needle, string $haystack): void
    {
        $this->assertTrue(
            str_contains($haystack, $needle),
            "Failed asserting that '{$haystack}' contains '{$needle}'",
        );
    }
}
