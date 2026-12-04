<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Actions\ActionEffect;
use Cboxdk\StatamicMcp\Actions\Contracts\OperationStore;
use Cboxdk\StatamicMcp\Actions\Operations\IdempotentWrite;
use Cboxdk\StatamicMcp\Actions\Operations\Operation;
use Cboxdk\StatamicMcp\Actions\Operations\OperationCoordinator;
use Cboxdk\StatamicMcp\Actions\Operations\OperationIntent;
use Cboxdk\StatamicMcp\Approvals\Approvals;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\File;

/*
 * Listing a person's approvals (the dashboard badge and the Approvals page)
 * must not decrypt everybody's: each record carries a keyed hash of its actor.
 */

final class AlCountingEncrypter extends Encrypter
{
    public int $decrypts = 0;

    public function decrypt($payload, $unserialize = true)
    {
        $this->decrypts++;

        return parent::decrypt($payload, $unserialize);
    }
}

beforeEach(function () {
    $this->alDir = sys_get_temp_dir() . '/mcp-approval-listing-' . bin2hex(random_bytes(8));
    File::makeDirectory($this->alDir, 0700, true);
});

afterEach(function () {
    File::deleteDirectory($this->alDir);
});

function alStore(string $driver, string $dir): OperationStore
{
    require_once __DIR__ . '/../../Support/operation-store.php';
    if ($driver === 'database') {
        $pdo = new PDO('sqlite:' . $dir . '/operations.sqlite');
        $pdo->exec('CREATE TABLE mcp_operations (id VARCHAR(64) PRIMARY KEY, version INTEGER, payload TEXT, state VARCHAR(32), expires_at INTEGER)');
        $pdo->exec('CREATE TABLE mcp_operation_capacity (id INTEGER PRIMARY KEY, record_count INTEGER)');
        $pdo->exec('INSERT INTO mcp_operation_capacity VALUES (1, 0)');

        return mcpWorkerOperationStore('database', $dir . '/operations.sqlite');
    }

    return mcpWorkerOperationStore('file', $dir . '/operations');
}

function alApprovals(OperationStore $store, Encrypter $encrypter): Approvals
{
    return new Approvals($store, new OperationCoordinator($store, $encrypter), new IdempotentWrite($store, $encrypter), $encrypter);
}

function alRequest(Approvals $approvals, string $actor): Operation
{
    $intent = OperationIntent::forToolCall(bin2hex(random_bytes(32)), $actor, 'token:1', 'entries', 'delete', ActionEffect::Delete,
        'default', 'editor', 'http', ['action' => 'delete', 'collection' => 'pages', 'id' => bin2hex(random_bytes(4))]);

    return $approvals->request($intent, ['description' => 'Delete an entry']);
}

it('lists only the actor\'s approvals without decrypting anyone else\'s', function (string $driver) {
    config(['statamic.mcp.approvals.channels' => 'none']);
    $store = alStore($driver, $this->alDir);
    $encrypter = new AlCountingEncrypter(str_repeat('k', 32), 'aes-256-cbc');
    $approvals = alApprovals($store, $encrypter);
    $mine = alRequest($approvals, 'user:1');
    alRequest($approvals, 'user:2');
    alRequest($approvals, 'user:2');

    expect($mine->approver)->toMatch('/^[a-f0-9]{64}$/')
        ->and($store->find($mine->id)?->approver)->toBe($mine->approver);

    $encrypter->decrypts = 0;
    expect($approvals->pendingCountFor('user:1'))->toBe(1)
        ->and($encrypter->decrypts)->toBe(1);

    $encrypter->decrypts = 0;
    expect(array_column($approvals->pendingFor('user:1'), 'id'))->toBe([$mine->id])
        ->and($encrypter->decrypts)->toBe(2);

    expect($approvals->pendingCountFor('user:3'))->toBe(0);
})->with(['file', 'database']);

it('keeps the approver hash through every transition', function () {
    config(['statamic.mcp.approvals.channels' => 'none']);
    $store = alStore('file', $this->alDir);
    $approvals = alApprovals($store, new Encrypter(str_repeat('k', 32), 'aes-256-cbc'));
    $pending = alRequest($approvals, 'user:1');
    $approvals->approve($pending->id, 'user:1');

    expect($store->find($pending->id)?->approver)->toBe($pending->approver);
    expect(fn () => $store->transition($pending, new Operation($pending->id, $pending->bindingDigest, $pending->state, $pending->version + 1,
        $pending->expiresAt, null, $pending->encryptedIntent, null, $pending->encryptedPreview, hash('sha256', 'someone else'))))
        ->toThrow(InvalidArgumentException::class);
});

it('still finds approvals recorded under a previous app key or before the hash existed', function () {
    config(['statamic.mcp.approvals.channels' => 'none']);
    $store = alStore('file', $this->alDir);
    $old = new Encrypter(str_repeat('o', 32), 'aes-256-cbc');
    $rotated = alRequest(alApprovals($store, $old), 'user:1');

    // A record written before approvals carried the hash.
    $legacy = alRequest(alApprovals($store, $old), 'user:1');
    $path = $this->alDir . '/operations/' . $legacy->id . '.json';
    $record = json_decode((string) file_get_contents($path), true);
    unset($record['approver']);
    file_put_contents($path, json_encode($record));

    $current = (new Encrypter(str_repeat('n', 32), 'aes-256-cbc'))->previousKeys([str_repeat('o', 32)]);
    expect(array_column(alApprovals($store, $current)->pendingFor('user:1'), 'id'))
        ->toEqualCanonicalizing([$rotated->id, $legacy->id]);
});
