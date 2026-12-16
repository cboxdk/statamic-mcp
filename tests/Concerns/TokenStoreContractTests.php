<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Concerns;

use Carbon\Carbon;
use Cboxdk\StatamicMcp\Actions\CapabilitySnapshot;
use Cboxdk\StatamicMcp\Contracts\TokenStore;
use Cboxdk\StatamicMcp\Storage\Tokens\McpTokenData;

/**
 * Shared contract tests for all TokenStore implementations.
 *
 * Classes using this trait must implement createStore().
 */
trait TokenStoreContractTests
{
    abstract protected function createStore(): TokenStore;

    public function test_capability_consent_survives_storage_import_and_secret_rotation(): void
    {
        $store = $this->createStore();
        $snapshot = new CapabilitySnapshot(['example/addon/draft' => hash('sha256', 'definition')]);
        $token = $store->create('user-1', 'Consent', 'old-hash', ['entries:write', 'entries:read'], null, capabilities: $snapshot);
        $this->assertSame($snapshot->toStored(), $store->find($token->id)->capabilities->toStored());
        $updated = $store->update($token->id, ['name' => 'Renamed', 'tokenHash' => 'new-hash']);
        $this->assertSame($snapshot->toStored(), $updated->capabilities->toStored());
        $store->delete($token->id);
        $imported = $store->import($updated);
        $this->assertSame($snapshot->toStored(), $imported->capabilities->toStored());
        $this->assertSame($snapshot->toStored(), $store->findByHash('new-hash')->capabilities->toStored());
        $forged = $store->update($token->id, ['capabilities' => ['example/addon/admin' => hash('sha256', 'other')]]);
        $this->assertSame($snapshot->toStored(), $forged->capabilities->toStored());
        $reordered = $store->update($token->id, ['scopes' => ['entries:read', 'entries:write']]);
        $this->assertSame($snapshot->toStored(), $reordered->capabilities->toStored());
        // Fewer scopes keep the grant and its audience; a scope never approved stays unapproved.
        $snapshot = new CapabilitySnapshot([], scopes: ['entries:read' => hash('sha256', 'r'), 'entries:write' => hash('sha256', 'w')], resource: 'https://example.test/mcp/statamic');
        $token = $store->create('user-1', 'OAuth', 'oauth-hash', ['entries:read', 'entries:write'], null, capabilities: $snapshot);
        $narrowed = $store->update($token->id, ['scopes' => ['entries:read', 'terms:read']])->capabilities;
        $this->assertSame([$snapshot->grantId, $snapshot->resource, ['entries:read' => hash('sha256', 'r')]], [$narrowed?->grantId, $narrowed?->resource, $narrowed?->scopes]);
    }

    public function test_create_and_find_by_hash(): void
    {
        $store = $this->createStore();
        $expiresAt = Carbon::now()->addDays(30);

        $token = $store->create(
            userId: 'user-1',
            name: 'My Token',
            tokenHash: 'hash_abc',
            scopes: ['entries:read', 'entries:write'],
            expiresAt: $expiresAt,
        );

        $this->assertInstanceOf(McpTokenData::class, $token);
        $this->assertSame('user-1', $token->userId);
        $this->assertSame('My Token', $token->name);
        $this->assertSame('hash_abc', $token->tokenHash);
        $this->assertSame(['entries:read', 'entries:write'], $token->scopes);
        $this->assertNotNull($token->expiresAt);
        $this->assertInstanceOf(Carbon::class, $token->createdAt);

        $found = $store->findByHash('hash_abc');
        $this->assertNotNull($found);
        $this->assertSame($token->id, $found->id);
        $this->assertSame('user-1', $found->userId);
        $this->assertSame('My Token', $found->name);
        $this->assertSame('hash_abc', $found->tokenHash);
        $this->assertSame(['entries:read', 'entries:write'], $found->scopes);
    }

    public function test_find_by_id(): void
    {
        $store = $this->createStore();

        $token = $store->create(
            userId: 'user-1',
            name: 'Test Token',
            tokenHash: 'hash_find_id',
            scopes: ['*'],
            expiresAt: null,
        );

        $found = $store->find($token->id);
        $this->assertNotNull($found);
        $this->assertSame($token->id, $found->id);
        $this->assertSame('Test Token', $found->name);
    }

    public function test_find_returns_null_for_missing(): void
    {
        $store = $this->createStore();

        $this->assertNull($store->find('nonexistent'));
        $this->assertNull($store->findByHash('nonexistent'));
    }

    public function test_update(): void
    {
        $store = $this->createStore();

        $token = $store->create(
            userId: 'user-1',
            name: 'Original',
            tokenHash: 'hash_update',
            scopes: ['entries:read'],
            expiresAt: null,
        );

        $updated = $store->update($token->id, [
            'name' => 'Updated Name',
            'scopes' => ['entries:read', 'entries:write'],
        ]);

        $this->assertNotNull($updated);
        $this->assertSame('Updated Name', $updated->name);
        $this->assertSame(['entries:read', 'entries:write'], $updated->scopes);
        $this->assertNotNull($updated->updatedAt);
    }

    public function test_scope_preconditions_cannot_restore_a_concurrently_removed_scope(): void
    {
        $store = $this->createStore();
        $original = ['entries:read', 'entries:write', 'users:write'];
        $token = $store->create('user-1', 'Migration', 'scope-precondition', $original, null);
        $store->update($token->id, ['scopes' => ['entries:read', 'users:write']]);
        try {
            $store->update($token->id, ['scopes' => ['entries:read', 'entries:write']], expectedScopes: $original);
            $this->fail('A stale migration must not restore entries:write.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Token changed since planning.', $error->getMessage());
        }
        $this->assertSame(['entries:read', 'users:write'], $store->find($token->id)->scopes);
        $changed = $store->update($token->id, ['scopes' => ['entries:read']], expectedScopes: ['users:write', 'entries:read']);
        $this->assertSame(['entries:read'], $changed->scopes);
    }

    public function test_update_token_hash(): void
    {
        $store = $this->createStore();

        $token = $store->create(
            userId: 'user-1',
            name: 'Hash Update',
            tokenHash: 'old_hash',
            scopes: ['*'],
            expiresAt: null,
        );

        $updated = $store->update($token->id, [
            'tokenHash' => 'new_hash',
        ]);

        $this->assertNotNull($updated);
        $this->assertSame('new_hash', $updated->tokenHash);

        // Old hash should no longer work
        $this->assertNull($store->findByHash('old_hash'));

        // New hash should work
        $found = $store->findByHash('new_hash');
        $this->assertNotNull($found);
        $this->assertSame($token->id, $found->id);
    }

    public function test_update_returns_null_for_missing(): void
    {
        $store = $this->createStore();

        $result = $store->update('nonexistent', ['name' => 'Nope']);
        $this->assertNull($result);
    }

    public function test_delete(): void
    {
        $store = $this->createStore();

        $token = $store->create(
            userId: 'user-1',
            name: 'Delete Me',
            tokenHash: 'hash_delete',
            scopes: ['*'],
            expiresAt: null,
        );

        $result = $store->delete($token->id);
        $this->assertTrue($result);
        $this->assertNull($store->find($token->id));
        $this->assertNull($store->findByHash('hash_delete'));
    }

    public function test_delete_returns_false_for_missing(): void
    {
        $store = $this->createStore();

        $this->assertFalse($store->delete('nonexistent'));
    }

    public function test_delete_for_user(): void
    {
        $store = $this->createStore();

        $store->create('user-1', 'Token A', 'hash_a', ['*'], null);
        $store->create('user-1', 'Token B', 'hash_b', ['*'], null);
        $token3 = $store->create('user-2', 'Token C', 'hash_c', ['*'], null);

        $deleted = $store->deleteForUser('user-1');
        $this->assertSame(2, $deleted);

        $all = $store->listAll();
        $this->assertCount(1, $all);
        $this->assertSame($token3->id, $all->first()->id);
    }

    public function test_list_for_user(): void
    {
        $store = $this->createStore();

        $store->create('user-1', 'Token A', 'hash_lu_a', ['*'], null);
        $store->create('user-1', 'Token B', 'hash_lu_b', ['*'], null);
        $store->create('user-2', 'Token C', 'hash_lu_c', ['*'], null);

        $user1Tokens = $store->listForUser('user-1');
        $this->assertCount(2, $user1Tokens);

        $user2Tokens = $store->listForUser('user-2');
        $this->assertCount(1, $user2Tokens);
    }

    public function test_list_all(): void
    {
        $store = $this->createStore();

        $store->create('user-1', 'Token A', 'hash_la_a', ['*'], null);
        $store->create('user-2', 'Token B', 'hash_la_b', ['*'], null);

        $all = $store->listAll();
        $this->assertCount(2, $all);
    }

    public function test_prune_expired(): void
    {
        $store = $this->createStore();

        // Expired token
        $store->create('user-1', 'Expired', 'hash_exp', ['*'], Carbon::now()->subDay());
        // Valid token
        $store->create('user-1', 'Valid', 'hash_val', ['*'], Carbon::now()->addDay());
        // No expiry token
        $store->create('user-1', 'Forever', 'hash_for', ['*'], null);

        $pruned = $store->pruneExpired();
        $this->assertSame(1, $pruned);

        $all = $store->listAll();
        $this->assertCount(2, $all);

        // Expired token should be gone
        $this->assertNull($store->findByHash('hash_exp'));
        // Others remain
        $this->assertNotNull($store->findByHash('hash_val'));
        $this->assertNotNull($store->findByHash('hash_for'));
    }

    public function test_prune_expired_removes_every_expired_token_and_keeps_the_rest_findable(): void
    {
        // The single-token case above cannot catch a batched index write that
        // drops the wrong entries, or that writes the index once and forgets
        // the removals after the first. Prune several at once, interleaved
        // with survivors, and check both halves.
        $store = $this->createStore();

        for ($i = 0; $i < 12; $i++) {
            $store->create('user-1', "Expired {$i}", "hash_batch_exp_{$i}", ['*'], Carbon::now()->subDay());
            $store->create('user-1', "Valid {$i}", "hash_batch_val_{$i}", ['*'], Carbon::now()->addDay());
        }

        $this->assertSame(12, $store->pruneExpired());
        $this->assertCount(12, $store->listAll());

        for ($i = 0; $i < 12; $i++) {
            $this->assertNull($store->findByHash("hash_batch_exp_{$i}"), "expired token {$i} still resolves");
            $this->assertNotNull($store->findByHash("hash_batch_val_{$i}"), "valid token {$i} lost from the index");
        }
    }

    public function test_delete_for_user_keeps_other_users_findable(): void
    {
        $store = $this->createStore();

        for ($i = 0; $i < 8; $i++) {
            $store->create('user-doomed', "Doomed {$i}", "hash_del_doomed_{$i}", ['*'], null);
            $store->create('user-kept', "Kept {$i}", "hash_del_kept_{$i}", ['*'], null);
        }

        $this->assertSame(8, $store->deleteForUser('user-doomed'));

        for ($i = 0; $i < 8; $i++) {
            $this->assertNull($store->findByHash("hash_del_doomed_{$i}"));
            $this->assertNotNull($store->findByHash("hash_del_kept_{$i}"), "kept token {$i} lost from the index");
        }
    }

    public function test_mark_as_used(): void
    {
        $store = $this->createStore();

        $token = $store->create('user-1', 'Use Me', 'hash_use', ['*'], null);
        $this->assertNull($token->lastUsedAt);

        $store->markAsUsed($token->id);

        $found = $store->find($token->id);
        $this->assertNotNull($found);
        $this->assertNotNull($found->lastUsedAt);
        $this->assertInstanceOf(Carbon::class, $found->lastUsedAt);
    }

    public function test_import_preserves_id(): void
    {
        $store = $this->createStore();
        $now = Carbon::now();

        $original = new McpTokenData(
            id: 'a18a1aae-89f1-4f6a-b23f-53b981747aa1',
            userId: 'user-1',
            name: 'Imported Token',
            tokenHash: 'hash_import',
            scopes: ['entries:read', 'entries:write'],
            lastUsedAt: $now->copy()->subHour(),
            expiresAt: $now->copy()->addDays(60),
            createdAt: $now->copy()->subDays(10),
            updatedAt: $now->copy()->subDays(5),
        );

        $imported = $store->import($original);
        $this->assertSame('a18a1aae-89f1-4f6a-b23f-53b981747aa1', $imported->id);
        $this->assertSame('user-1', $imported->userId);
        $this->assertSame('Imported Token', $imported->name);
        $this->assertSame('hash_import', $imported->tokenHash);
        $this->assertSame(['entries:read', 'entries:write'], $imported->scopes);
        $this->assertNotNull($imported->lastUsedAt);
        $this->assertNotNull($imported->expiresAt);

        $found = $store->find('a18a1aae-89f1-4f6a-b23f-53b981747aa1');
        $this->assertNotNull($found);
        $this->assertSame('Imported Token', $found->name);
    }
}
