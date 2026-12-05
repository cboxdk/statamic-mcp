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

it('counts keyed writes against the same share and frees it when records expire', function (string $driver) {
    $store = oalStore($driver, $this->oalDir, 16);
    $writes = new IdempotentWrite($store, app(Encrypter::class), 60);
    $run = fn (string $actor, string $key): array => $writes->run(
        IdempotentWrite::intent($key, $actor, 'token:1', 'entries', 'update', ActionEffect::Edit, 'default', 'editor', 'http', ['k' => $key]),
        fn (): array => ['success' => true], fn (): ?string => 'committed');

    expect($run('user:a', 'key-0001')['status'])->toBe('executed')
        ->and($run('user:a', 'key-0002')['status'])->toBe('executed');
    // A retry of an existing key still finds its record.
    expect($run('user:a', 'key-0001')['status'])->toBe('replayed');
    expect(fn () => $run('user:a', 'key-0003'))->toThrow(OperationLimitReached::class);
    expect($run('user:b', 'key-0001')['status'])->toBe('executed');

    $this->travel(61)->seconds();
    expect($run('user:a', 'key-0003')['status'])->toBe('executed');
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
