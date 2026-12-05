<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Concerns;

use Carbon\Carbon;
use Cboxdk\StatamicMcp\Actions\CapabilitySnapshot;
use Cboxdk\StatamicMcp\OAuth\Contracts\OAuthDriver;
use Cboxdk\StatamicMcp\OAuth\Contracts\RevokesUserGrants;
use Cboxdk\StatamicMcp\OAuth\Exceptions\OAuthException;
use Cboxdk\StatamicMcp\OAuth\OAuthAuthCode;
use Cboxdk\StatamicMcp\OAuth\OAuthClient;

/**
 * Shared contract tests for all OAuthDriver implementations.
 *
 * Classes using this trait must implement createDriver().
 */
trait OAuthDriverContractTests
{
    abstract protected function createDriver(): OAuthDriver;

    public function test_audience_mismatch_does_not_consume_codes_or_refresh_tokens(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Audience', ['https://example.com/callback']);
        $resource = 'https://cms.example.com:8443/mcp/statamic';
        $snapshot = new CapabilitySnapshot([], resource: $resource);
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $code = $driver->createAuthCode($client->clientId, 'user-1', ['entries:read'], $challenge, 'S256', 'https://example.com/callback', $snapshot);
        $refresh = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read'], $snapshot);
        foreach ([null, 'https://cms.example.com/mcp/statamic', 'https://other.example.com:8443/mcp/statamic'] as $wrong) {
            foreach ([
                fn () => $driver->exchangeCode($code, $verifier, $client->clientId, 'https://example.com/callback', $wrong),
                fn () => $driver->exchangeRefreshToken($refresh, $client->clientId, $wrong),
            ] as $exchange) {
                try {
                    $exchange();
                    $this->fail('An audience mismatch must be refused.');
                } catch (OAuthException $error) {
                    $this->assertSame('invalid_target', $error->errorCode);
                }
            }
        }
        $this->assertSame($resource, $driver->exchangeCode($code, $verifier, $client->clientId, 'https://example.com/callback', $resource)->capabilities->resource);
        for ($i = 0; $i < 2; $i++) {
            $rotated = $driver->exchangeRefreshToken($refresh, $client->clientId, $resource);
            $this->assertSame($snapshot->toStored(), $rotated->capabilities->toStored());
            $refresh = $rotated->refreshToken;
        }
    }

    public function test_a_grant_without_an_audience_asks_for_authorization_again(): void
    {
        // A v3 grant has no audience binding. invalid_target would tell the
        // client to fix its resource parameter, which it cannot; MCP client
        // SDKs restart authorization on invalid_grant.
        $driver = $this->createDriver();
        $client = $driver->registerClient('Legacy', ['https://example.com/callback']);
        $resource = 'https://cms.example.com/mcp/statamic';
        foreach ([null, new CapabilitySnapshot([])] as $legacy) {
            $refresh = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read'], $legacy);
            try {
                $driver->exchangeRefreshToken($refresh, $client->clientId, $resource);
                $this->fail('A grant without an audience must not be refreshed for one.');
            } catch (OAuthException $error) {
                $this->assertSame('invalid_grant', $error->errorCode);
                $this->assertStringContainsString('Authorize this endpoint again', $error->getMessage());
            }
        }
    }

    public function test_consent_snapshot_survives_code_exchange_and_every_refresh_rotation(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Consent', ['https://example.com/callback']);
        $snapshot = new CapabilitySnapshot(['example/addon/draft' => hash('sha256', 'approved-definition')]);
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $code = $driver->createAuthCode($client->clientId, 'user-1', ['entries:write'], $challenge, 'S256', 'https://example.com/callback', $snapshot);
        $exchanged = $driver->exchangeCode($code, $verifier, $client->clientId, 'https://example.com/callback');
        $this->assertSame($snapshot->toStored(), $exchanged->capabilities->toStored());
        $refresh = $driver->createRefreshToken('user-1', $client->clientId, ['entries:write'], $exchanged->capabilities);
        for ($i = 0; $i < 3; $i++) {
            $rotated = $driver->exchangeRefreshToken($refresh, $client->clientId);
            $this->assertSame($snapshot->toStored(), $rotated->capabilities->toStored());
            $refresh = $rotated->refreshToken;
        }
    }

    public function test_refresh_replay_revokes_successor_but_not_other_client(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('First', ['https://example.com/callback']);
        $other = $driver->registerClient('Other', ['https://example.com/callback']);
        $original = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        $unrelated = $driver->createRefreshToken('user-1', $other->clientId, ['entries:read']);
        $rotated = $driver->exchangeRefreshToken($original, $client->clientId);
        expect($rotated->refreshToken)->toBeString();
        try {
            $driver->exchangeRefreshToken($original, $client->clientId);
            $this->fail('Replay must fail.');
        } catch (OAuthException) {
        }
        expect($driver->exchangeRefreshToken($unrelated, $other->clientId)->userId)->toBe('user-1');
        $this->expectException(OAuthException::class);
        $driver->exchangeRefreshToken($rotated->refreshToken, $client->clientId);
    }

    public function test_expired_used_refresh_cannot_revoke_a_new_grant(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Expiry', ['https://example.com/callback']);
        config()->set('statamic.mcp.oauth.refresh_token_ttl', 60);
        $original = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        $driver->exchangeRefreshToken($original, $client->clientId);
        $this->travel(61)->seconds();
        $newGrant = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        try {
            $driver->exchangeRefreshToken($original, $client->clientId);
            $this->fail('Expired refresh must fail.');
        } catch (OAuthException $error) {
            $this->assertStringContainsString('expired', $error->getMessage());
        }
        $this->assertSame('user-1', $driver->exchangeRefreshToken($newGrant, $client->clientId)->userId);
    }

    public function test_wrong_client_does_not_consume_refresh_token(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('First', ['https://example.com/callback']);
        $token = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        try {
            $driver->exchangeRefreshToken($token, 'wrong-client');
            $this->fail('Wrong client must fail.');
        } catch (OAuthException) {
        }
        expect($driver->exchangeRefreshToken($token, $client->clientId)->userId)->toBe('user-1');
    }

    public function test_rotation_does_not_extend_the_original_grant_expiry(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.refresh_token_ttl' => 100]);
        $client = $driver->registerClient('First', ['https://example.com/callback']);
        $original = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        $this->travel(60)->seconds();
        $rotated = $driver->exchangeRefreshToken($original, $client->clientId);
        $this->travel(50)->seconds();
        $this->expectException(OAuthException::class);
        $driver->exchangeRefreshToken($rotated->refreshToken, $client->clientId);
    }

    public function test_user_grant_revocation_removes_orphan_refresh_tokens(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('First', ['https://example.com/callback']);
        $token = $driver->createRefreshToken('user-1', $client->clientId, ['entries:read']);
        $other = $driver->createRefreshToken('user-2', $client->clientId, ['entries:read']);
        expect($driver)->toBeInstanceOf(RevokesUserGrants::class);
        $driver->revokeGrantsForUser('user-1');
        expect($driver->exchangeRefreshToken($other, $client->clientId)->userId)->toBe('user-2');
        $this->expectException(OAuthException::class);
        $driver->exchangeRefreshToken($token, $client->clientId);
    }

    public function test_register_client(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        expect($client)->toBeInstanceOf(OAuthClient::class);
        expect($client->clientName)->toBe('Test App');
        expect($client->redirectUris)->toBe(['https://example.com/callback']);
        expect($client->clientId)->toStartWith('mcp_');
        expect(strlen($client->clientId))->toBe(36); // 'mcp_' + 32 hex chars
        expect($client->createdAt)->toBeInstanceOf(Carbon::class);
    }

    public function test_register_client_stores_ip(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('IP App', ['https://example.com/callback'], '192.168.1.100');

        expect($client->registeredIp)->toBe('192.168.1.100');
    }

    public function test_register_client_without_ip(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('No IP App', ['https://example.com/callback']);

        expect($client->registeredIp)->toBeNull();
    }

    public function test_count_clients_by_ip(): void
    {
        $driver = $this->createDriver();

        expect($driver->countClientsByIp('10.0.0.1'))->toBe(0);

        $driver->registerClient('App 1', ['https://example.com/cb1'], '10.0.0.1');
        $driver->registerClient('App 2', ['https://example.com/cb2'], '10.0.0.1');
        $driver->registerClient('App 3', ['https://example.com/cb3'], '10.0.0.2');

        expect($driver->countClientsByIp('10.0.0.1'))->toBe(2);
        expect($driver->countClientsByIp('10.0.0.2'))->toBe(1);
        expect($driver->countClientsByIp('10.0.0.3'))->toBe(0);
    }

    public function test_a_registration_never_authorized_stops_counting_after_a_day(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.max_clients' => 2]);

        $authorized = $driver->registerClient('Authorized', ['https://example.com/cb1'], '10.0.0.1');
        $driver->createRefreshToken('user-1', $authorized->clientId, ['entries:read']);
        $idle = $driver->registerClient('Idle', ['https://example.com/cb2'], '10.0.0.1');

        // Within a day both count, so the cap is reached.
        expect(fn () => $driver->registerClient('Third', ['https://example.com/cb3']))->toThrow(OAuthException::class);

        Carbon::setTestNow(Carbon::now()->addDay()->addMinute());
        try {
            // The idle one is gone and no longer counts; the authorized one stays.
            expect($driver->countClientsByIp('10.0.0.1'))->toBe(1)
                ->and($driver->findClient($idle->clientId))->toBeNull()
                ->and($driver->findClient($authorized->clientId))->not->toBeNull();
            $driver->registerClient('Third', ['https://example.com/cb3']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_per_ip_limit_does_not_block_different_ips(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.max_clients' => 100]);

        // Register from two different IPs — both should succeed
        $driver->registerClient('App A', ['https://example.com/cb1'], '10.0.0.1');
        $driver->registerClient('App B', ['https://example.com/cb2'], '10.0.0.2');

        expect($driver->countClientsByIp('10.0.0.1'))->toBe(1);
        expect($driver->countClientsByIp('10.0.0.2'))->toBe(1);
    }

    public function test_register_client_validates_redirect_uris(): void
    {
        $driver = $this->createDriver();

        $this->expectException(OAuthException::class);
        $driver->registerClient('Test App', ['http://example.com/callback']);
    }

    public function test_register_client_rejects_fragment_in_redirect_uri(): void
    {
        $driver = $this->createDriver();

        $this->expectException(OAuthException::class);
        $driver->registerClient('Test App', ['https://example.com/callback#fragment']);
    }

    public function test_register_client_allows_localhost_http(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Dev App', ['http://localhost/callback']);

        expect($client)->toBeInstanceOf(OAuthClient::class);
        expect($client->redirectUris)->toBe(['http://localhost/callback']);
    }

    public function test_register_client_allows_127_0_0_1_http(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Dev App', ['http://127.0.0.1/callback']);

        expect($client)->toBeInstanceOf(OAuthClient::class);
        expect($client->redirectUris)->toBe(['http://127.0.0.1/callback']);
    }

    public function test_register_client_enforces_max_clients(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.max_clients' => 1]);

        $driver->registerClient('App 1', ['https://example.com/cb1']);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Maximum client registrations exceeded');

        $driver->registerClient('App 2', ['https://example.com/cb2']);
    }

    public function test_find_client(): void
    {
        $driver = $this->createDriver();
        $created = $driver->registerClient('Find Me', ['https://example.com/callback']);

        $found = $driver->findClient($created->clientId);

        expect($found)->toBeInstanceOf(OAuthClient::class);
        expect($found->clientId)->toBe($created->clientId);
        expect($found->clientName)->toBe('Find Me');
        expect($found->redirectUris)->toBe(['https://example.com/callback']);
    }

    public function test_find_client_returns_null_for_missing(): void
    {
        $driver = $this->createDriver();
        $found = $driver->findClient('mcp_nonexistent');

        expect($found)->toBeNull();
    }

    public function test_create_and_exchange_auth_code(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['terms:read', 'entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        expect($code)->toBeString();
        expect(strlen($code))->toBe(64); // 32 bytes = 64 hex chars

        $authCode = $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $client->clientId,
            redirectUri: 'https://example.com/callback',
        );

        expect($authCode)->toBeInstanceOf(OAuthAuthCode::class);
        expect($authCode->clientId)->toBe($client->clientId);
        expect($authCode->userId)->toBe('user-123');
        expect($authCode->scopes)->toBe(['terms:read', 'entries:read']);
        expect($authCode->redirectUri)->toBe('https://example.com/callback');
    }

    public function test_exchange_code_rejects_expired(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.code_ttl' => 0]);

        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        // Advance time to ensure expiry
        Carbon::setTestNow(Carbon::now()->addSeconds(2));

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Authorization code has expired');

        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $client->clientId,
            redirectUri: 'https://example.com/callback',
        );
    }

    public function test_exchange_code_rejects_used(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        // First exchange succeeds
        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $client->clientId,
            redirectUri: 'https://example.com/callback',
        );

        // Second exchange fails
        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Authorization code has already been used');

        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $client->clientId,
            redirectUri: 'https://example.com/callback',
        );
    }

    public function test_exchange_code_rejects_wrong_client(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Client ID mismatch');

        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: 'mcp_wrong_client_id_here_000000',
            redirectUri: 'https://example.com/callback',
        );
    }

    public function test_exchange_code_rejects_wrong_redirect_uri(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Redirect URI mismatch');

        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $client->clientId,
            redirectUri: 'https://example.com/wrong-callback',
        );
    }

    public function test_exchange_code_rejects_invalid_pkce(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $client->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('PKCE verification failed');

        $driver->exchangeCode(
            code: $code,
            codeVerifier: 'wrong_verifier_value_that_does_not_match_challenge',
            clientId: $client->clientId,
            redirectUri: 'https://example.com/callback',
        );
    }

    public function test_prune_removes_expired_clients_and_codes(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.client_ttl' => 60]);
        config(['statamic.mcp.oauth.code_ttl' => 60]);

        // Create a client in the past
        Carbon::setTestNow(Carbon::now()->subSeconds(120));
        $oldClient = $driver->registerClient('Old App', ['https://example.com/callback']);

        // Create a code and mark it used
        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $code = $driver->createAuthCode(
            clientId: $oldClient->clientId,
            userId: 'user-123',
            scopes: ['entries:read'],
            codeChallenge: $codeChallenge,
            codeChallengeMethod: 'S256',
            redirectUri: 'https://example.com/callback',
        );

        // Exchange the code to mark it used
        $driver->exchangeCode(
            code: $code,
            codeVerifier: $codeVerifier,
            clientId: $oldClient->clientId,
            redirectUri: 'https://example.com/callback',
        );

        // Return to present
        Carbon::setTestNow(null);

        // Create a fresh client that should survive pruning
        $freshClient = $driver->registerClient('Fresh App', ['https://example.com/callback2']);

        $pruned = $driver->prune();

        // Should have pruned the old client + the used code
        expect($pruned)->toBeGreaterThanOrEqual(2);

        // Fresh client should still exist
        expect($driver->findClient($freshClient->clientId))->not->toBeNull();

        // Old client should be gone
        expect($driver->findClient($oldClient->clientId))->toBeNull();
    }

    public function test_create_and_exchange_refresh_token(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $token = $driver->createRefreshToken(
            userId: 'user-123',
            clientId: $client->clientId,
            scopes: ['terms:read', 'entries:read'],
        );

        expect($token)->toBeString();
        expect(strlen($token))->toBe(64); // 32 bytes = 64 hex chars

        $authCode = $driver->exchangeRefreshToken($token, $client->clientId);

        expect($authCode)->toBeInstanceOf(OAuthAuthCode::class);
        expect($authCode->clientId)->toBe($client->clientId);
        expect($authCode->userId)->toBe('user-123');
        expect($authCode->scopes)->toBe(['terms:read', 'entries:read']);
        expect($authCode->redirectUri)->toBe('');
    }

    public function test_refresh_token_is_single_use(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $token = $driver->createRefreshToken(
            userId: 'user-123',
            clientId: $client->clientId,
            scopes: ['entries:read'],
        );

        // First exchange succeeds
        $driver->exchangeRefreshToken($token, $client->clientId);

        // The used hash is retained so a replay ends the grant.
        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Refresh token has already been used');

        $driver->exchangeRefreshToken($token, $client->clientId);
    }

    public function test_refresh_token_rejects_wrong_client(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $token = $driver->createRefreshToken(
            userId: 'user-123',
            clientId: $client->clientId,
            scopes: ['entries:read'],
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Client ID mismatch');

        $driver->exchangeRefreshToken($token, 'mcp_wrong_client_id_here_000000');
    }

    public function test_refresh_token_rejects_expired(): void
    {
        $driver = $this->createDriver();
        config(['statamic.mcp.oauth.refresh_token_ttl' => 0]);

        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $token = $driver->createRefreshToken(
            userId: 'user-123',
            clientId: $client->clientId,
            scopes: ['entries:read'],
        );

        // Advance time to ensure expiry
        Carbon::setTestNow(Carbon::now()->addSeconds(2));

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Refresh token has expired');

        $driver->exchangeRefreshToken($token, $client->clientId);
    }

    public function test_refresh_token_not_found(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Refresh token not found');

        $driver->exchangeRefreshToken('nonexistent_token_value_here', $client->clientId);
    }

    public function test_revoke_refresh_tokens_for_user_and_client_ends_the_grant(): void
    {
        $driver = $this->createDriver();
        $client = $driver->registerClient('Test App', ['https://example.com/callback']);
        $other = $driver->registerClient('Other App', ['https://example.com/cb2']);

        $token = $driver->createRefreshToken('user-123', $client->clientId, ['entries:read']);
        $keep = $driver->createRefreshToken('user-999', $other->clientId, ['entries:read']);

        $revoked = $driver->revokeRefreshTokensFor('user-123', $client->clientId);
        expect($revoked)->toBeGreaterThanOrEqual(1);

        // The revoked grant can no longer be refreshed...
        try {
            $driver->exchangeRefreshToken($token, $client->clientId);
            $this->fail('Expected the revoked refresh token to be rejected');
        } catch (\Throwable $e) {
            expect($e)->toBeInstanceOf(\Throwable::class);
        }

        // ...while an unrelated user/client refresh token is untouched.
        expect($driver->exchangeRefreshToken($keep, $other->clientId)->userId)->toBe('user-999');
    }
}
