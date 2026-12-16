<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature\OAuth;

use Cboxdk\StatamicMcp\Actions\CapabilitySnapshot;
use Cboxdk\StatamicMcp\Auth\TokenService;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Statamic\Facades\User;

/** An OAuth connection edited in Tools > MCP keeps working with fewer scopes and refuses more. */
class OAuthTokenScopeEditTest extends TestCase
{
    public function test_removing_a_scope_keeps_the_token_working_and_adding_one_is_refused(): void
    {
        $user = User::make()->email('editor@example.test')->makeSuper();
        $user->save();
        $tokens = app(TokenService::class);
        $snapshot = new CapabilitySnapshot([], scopes: [
            'entries:read' => hash('sha256', 'read'),
            'entries:write' => hash('sha256', 'write'),
        ], resource: 'http://localhost/mcp/statamic');
        ['token' => $plain, 'model' => $token] = $tokens->createToken((string) $user->id(), 'Client (OAuth)', ['entries:read', 'entries:write'],
            oauthClientId: 'mcp_client', oauthClientName: 'Client', capabilities: $snapshot);
        $initialize = fn () => $this->postJson('/mcp/statamic', ['jsonrpc' => '2.0', 'method' => 'initialize', 'id' => 1], ['Authorization' => 'Bearer ' . $plain]);
        $initialize()->assertOk();

        $this->actingAs($user)
            ->putJson(cp_route('statamic-mcp.tokens.update', ['token' => $token->id]), ['name' => 'Client (OAuth)', 'scopes' => ['entries:read']])
            ->assertOk();

        $narrowed = $tokens->listTokensForUser((string) $user->id())->first();
        $this->assertSame(['entries:read'], $narrowed->scopes);
        $this->assertSame($snapshot->grantId, $narrowed->capabilities?->grantId);
        $this->assertSame(['entries:read'], array_keys($narrowed->capabilities->scopes));
        $initialize()->assertOk();

        $this->actingAs($user)
            ->putJson(cp_route('statamic-mcp.tokens.update', ['token' => $token->id]), ['scopes' => ['entries:read', 'entries:write']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes');
        $this->assertSame(['entries:read'], $tokens->listTokensForUser((string) $user->id())->first()?->scopes);
    }
}
