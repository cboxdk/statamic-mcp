<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Actions\Operations;

final readonly class Operation
{
    public function __construct(
        public string $id,
        public string $bindingDigest,
        public OperationState $state,
        public int $version,
        public int $expiresAt,
        public ?string $encryptedResult = null,
        public ?string $encryptedIntent = null,
        public ?string $encryptedReconciliation = null,
        // What a person is asked to approve. Immutable, like the intent.
        public ?string $encryptedPreview = null,
        // Keyed hash of the actor the record belongs to (actorTag()): the
        // person an approval waits for, or the caller of a keyed write. A
        // listing skips other people's approvals without decrypting them, and
        // the store caps each actor's live records with it. Immutable.
        public ?string $approver = null,
    ) {
        if (! preg_match('/^[a-f0-9]{64}$/D', $id) || ! preg_match('/^[a-f0-9]{64}$/D', $bindingDigest)
            || $version < 1 || $expiresAt < 1 || ($encryptedResult !== null && strlen($encryptedResult) > 2_097_152)) {
            throw new \InvalidArgumentException('Invalid operation record.');
        }
        if ($encryptedIntent !== null && ($encryptedIntent === '' || strlen($encryptedIntent) > 32768)) {
            throw new \InvalidArgumentException('Invalid encrypted operation intent.');
        }
        if ($encryptedPreview !== null && ($encryptedPreview === '' || strlen($encryptedPreview) > 131072)) {
            throw new \InvalidArgumentException('Invalid encrypted operation preview.');
        }
        if ($approver !== null && ! preg_match('/^[a-f0-9]{64}$/D', $approver)) {
            throw new \InvalidArgumentException('Invalid operation approver.');
        }
        if (($state === OperationState::Reconciled) !== ($encryptedReconciliation !== null)
            || ($encryptedReconciliation !== null && ($encryptedReconciliation === '' || strlen($encryptedReconciliation) > 32768))) {
            throw new \InvalidArgumentException('A reconciled operation requires bounded recovery evidence.');
        }
        if ($encryptedResult !== null && $state !== OperationState::Succeeded) {
            throw new \InvalidArgumentException('Only completed operations may contain a result.');
        }
    }

    /** The keyed actor hash stored in $approver, under one application key. */
    public static function actorTag(string $actorId, string $key): string
    {
        return hash_hmac('sha256', 'statamic-mcp.approver:' . $actorId, $key);
    }

    /** Still holding its slot: not expired, or retained for reconciliation. */
    /** Waiting for a decision or running: what an actor's open share counts. */
    public function isOpen(int $now): bool
    {
        return $this->expiresAt > $now && in_array($this->state, self::OPEN_STATES, true);
    }

    /** @var list<OperationState> */
    public const OPEN_STATES = [OperationState::Prepared, OperationState::AwaitingApproval, OperationState::Ready, OperationState::Executing];

    public function isLive(int $now): bool
    {
        return $this->expiresAt > $now || in_array($this->state, [OperationState::Executing, OperationState::OutcomeUnknown], true);
    }

    public function transition(OperationState $next, ?string $encryptedResult = null, ?string $encryptedReconciliation = null, ?int $retainUntil = null): self
    {
        if ($retainUntil !== null && ($next !== OperationState::Reconciled || $retainUntil < $this->expiresAt)) {
            throw new \LogicException('Retention may only be extended for a reconciled operation.');
        }
        if (! $this->state->canTransitionTo($next)) {
            throw new \LogicException('Invalid operation transition.');
        }
        if ($this->expiresAt <= now()->getTimestamp() && in_array($next, [OperationState::Ready, OperationState::Executing], true)) {
            throw new \LogicException('Expired operation cannot start.');
        }

        return new self($this->id, $this->bindingDigest, $next, $this->version + 1, $retainUntil ?? $this->expiresAt, $encryptedResult, $this->encryptedIntent, $encryptedReconciliation, $this->encryptedPreview, $this->approver);
    }

    /** @return array{id: string, binding: string, state: string, version: int, expires_at: int, result: ?string, intent: ?string, reconciliation?: string, preview?: string, approver?: string} */
    public function toArray(): array
    {
        $data = ['id' => $this->id, 'binding' => $this->bindingDigest, 'state' => $this->state->value,
            'version' => $this->version, 'expires_at' => $this->expiresAt, 'result' => $this->encryptedResult, 'intent' => $this->encryptedIntent];
        // Preserve the exact serialization of existing v4 prepared records.
        if ($this->encryptedReconciliation !== null) {
            $data['reconciliation'] = $this->encryptedReconciliation;
        }
        if ($this->encryptedPreview !== null) {
            $data['preview'] = $this->encryptedPreview;
        }
        if ($this->approver !== null) {
            $data['approver'] = $this->approver;
        }

        return $data;
    }

    public static function fromJson(string $json): self
    {
        $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($value) || ! is_string($value['id'] ?? null) || ! is_string($value['binding'] ?? null)
            || ! is_string($value['state'] ?? null) || ! is_int($value['version'] ?? null)
            || ! is_int($value['expires_at'] ?? null) || ! array_key_exists('result', $value)
            || (! is_string($value['result']) && $value['result'] !== null)
            || (isset($value['intent']) && ! is_string($value['intent']))
            || (isset($value['reconciliation']) && ! is_string($value['reconciliation']))
            || (isset($value['preview']) && ! is_string($value['preview']))
            || (isset($value['approver']) && ! is_string($value['approver']))) {
            throw new \RuntimeException('Corrupt operation record.');
        }

        return new self($value['id'], $value['binding'], OperationState::from($value['state']), $value['version'], $value['expires_at'], $value['result'], $value['intent'] ?? null, $value['reconciliation'] ?? null, $value['preview'] ?? null, $value['approver'] ?? null);
    }
}
