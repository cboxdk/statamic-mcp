<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Actions\ActionEffect;
use Cboxdk\StatamicMcp\Actions\Contracts\OperationStore;
use Cboxdk\StatamicMcp\Actions\Operations\DatabaseOperationStore;
use Cboxdk\StatamicMcp\Actions\Operations\FileOperationStore;
use Cboxdk\StatamicMcp\Actions\Operations\IdempotentWrite;
use Cboxdk\StatamicMcp\Actions\Operations\Operation;
use Cboxdk\StatamicMcp\Actions\Operations\OperationCoordinator;
use Cboxdk\StatamicMcp\Actions\Operations\OperationIntent;
use Cboxdk\StatamicMcp\Actions\Operations\OperationLimitReached;
use Cboxdk\StatamicMcp\Actions\Operations\OperationState;
use Cboxdk\StatamicMcp\Approvals\Approvals;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
 * The operation store is shared. One token holder filling it with approval
 * requests or keyed writes must not lock everybody else out.
 */

beforeEach(function () {
    config(['statamic.mcp.approvals.channels' => 'none']);
    $this->oalDir = sys_get_temp_dir() . '/mcp-operation-limit-' . bin2hex(random_bytes(8));
    $this->oalMigration = require __DIR__ . '/../../../database/migrations/operations/0001_create_mcp_operations_table.php';
    $this->oalMigration->up();
});

afterEach(function () {
    $this->oalMigration->down();
    File::deleteDirectory($this->oalDir);
});

function oalStore(string $driver, string $dir, int $maxRecords): OperationStore
{
    return $driver === 'file' ? new FileOperationStore($dir, $maxRecords) : new DatabaseOperationStore(DB::connection(), $maxRecords);
}

function oalApprovals(OperationStore $store): Approvals
{
    $encrypter = app(Encrypter::class);

    return new Approvals($store, new OperationCoordinator($store, $encrypter), new IdempotentWrite($store, $encrypter), $encrypter);
}

function oalIntent(string $actor, string $id): OperationIntent
{
    return OperationIntent::forToolCall($id, $actor, 'token:1', 'entries', 'delete', ActionEffect::Delete,
        'default', 'editor', 'http', ['action' => 'delete', 'collection' => 'pages', 'id' => bin2hex(random_bytes(4))]);
}

it('refuses only the actor holding its share while others can still request approvals', function (string $driver) {
    // 16 slots: two live records per actor.
    $approvals = oalApprovals(oalStore($driver, $this->oalDir, 16));
    $approvals->request(oalIntent('user:a', bin2hex(random_bytes(32))), ['description' => 'Delete']);
    $approvals->request(oalIntent('user:a', bin2hex(random_bytes(32))), ['description' => 'Delete']);

    expect(fn () => $approvals->request(oalIntent('user:a', bin2hex(random_bytes(32))), ['description' => 'Delete']))
        ->toThrow(OperationLimitReached::class);

    $other = $approvals->request(oalIntent('user:b', bin2hex(random_bytes(32))), ['description' => 'Delete']);
    expect($other->state)->toBe(OperationState::AwaitingApproval)
        ->and($approvals->pendingCountFor('user:b'))->toBe(1);
})->with(['file', 'database']);

it('lets finished keyed writes hold a slot only up to half the store, and leaves stdio unrationed', function (string $driver) {
    // 16 slots: two open records per actor, eight held (finished within the retry window).
    $store = oalStore($driver, $this->oalDir, 16);
    $writes = new IdempotentWrite($store, app(Encrypter::class), 60);
    $run = fn (string $actor, string $key, string $transport = 'http'): array => $writes->run(
        IdempotentWrite::intent($key, $actor, 'token:1', 'entries', 'update', ActionEffect::Edit, 'default', 'editor', $transport, ['k' => $key]),
        fn (): array => ['success' => true], fn (): ?string => 'committed');

    // Finished writes are not open: more than the open share may run.
    foreach (range(1, 8) as $i) {
        expect($run('user:a', "key-a{$i}")['status'])->toBe('executed');
    }
    // A retry of an existing key still finds its record.
    expect($run('user:a', 'key-a1')['status'])->toBe('replayed');
    // Past half the store the actor waits for the retry window.
    expect(fn () => $run('user:a', 'key-a9'))->toThrow(OperationLimitReached::class);
    expect($run('user:b', 'key-b1')['status'])->toBe('executed');
    // The local operator carries no actor tag and is not rationed.
    expect($run('stdio', 'key-s1', 'stdio')['status'])->toBe('executed');

    $this->travel(61)->seconds();
    expect($run('user:a', 'key-a9')['status'])->toBe('executed');
})->with(['file', 'database']);

it('counts approvals still waiting against the open share', function (string $driver) {
    $store = oalStore($driver, $this->oalDir, 16);
    $approvals = oalApprovals($store);
    $writes = new IdempotentWrite($store, app(Encrypter::class), 60);
    $approvals->request(oalIntent('user:a', bin2hex(random_bytes(32))), ['description' => 'Delete']);
    $approvals->request(oalIntent('user:a', bin2hex(random_bytes(32))), ['description' => 'Delete']);

    // Open share full: a keyed write is refused too, until an approval is decided or expires.
    expect(fn () => $writes->run(
        IdempotentWrite::intent('key-x', 'user:a', 'token:1', 'entries', 'update', ActionEffect::Edit, 'default', 'editor', 'http', ['k' => 1]),
        fn (): array => ['success' => true], fn (): ?string => 'committed'))->toThrow(OperationLimitReached::class);
})->with(['file', 'database']);

it('prunes expired records before refusing a full store', function (string $driver) {
    $store = oalStore($driver, $this->oalDir, 1);
    $first = new Operation(bin2hex(random_bytes(32)), hash('sha256', 'binding'), OperationState::Prepared, 1, now()->addMinute()->getTimestamp());
    $second = new Operation(bin2hex(random_bytes(32)), hash('sha256', 'binding'), OperationState::Prepared, 1, now()->addHour()->getTimestamp());
    expect($store->create($first))->toBeTrue();
    expect(fn () => $store->create($second))->toThrow(RuntimeException::class, 'full');

    $this->travel(61)->seconds();

    expect($store->create($second))->toBeTrue()
        ->and($store->find($first->id))->toBeNull();
})->with(['file', 'database']);
