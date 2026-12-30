<?php

namespace Bherila\GenAiLaravel\Mcp;

use Bherila\GenAiLaravel\Contracts\MailboxAccessResolver;
use Bherila\GenAiLaravel\Mcp\Enums\McpRequestStatus;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestCancelled;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestClaimed;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestCompleted;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestExpired;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestFailed;
use Bherila\GenAiLaravel\Mcp\Events\McpRequestQueued;
use Bherila\GenAiLaravel\Mcp\Exceptions\McpQueueException;
use Bherila\GenAiLaravel\Mcp\Models\McpAttachment;
use Bherila\GenAiLaravel\Mcp\Models\McpClaimReceipt;
use Bherila\GenAiLaravel\Mcp\Models\McpDelivery;
use Bherila\GenAiLaravel\Mcp\Models\McpMailbox;
use Bherila\GenAiLaravel\Mcp\Models\McpRequest;
use Bherila\McpLaravelBridge\Json;
use Bherila\McpLaravelBridge\Schema\SchemaTraversal;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

final readonly class McpQueueService
{
    use DetectsConcurrencyErrors;

    public function __construct(
        private DatabaseManager $db,
        private MailboxAccessResolver $access,
        private SubmissionSchema $schemas,
        private LeaseTokenFactory $leaseTokens,
    ) {}

    public function enqueue(McpMailbox|string $mailbox, GenAiRequestPayload $payload, ?EnqueueOptions $options = null): McpRequest
    {
        $mailbox = is_string($mailbox) ? McpMailbox::query()->findOrFail($mailbox) : $mailbox;
        if (! $mailbox->enabled) {
            throw new McpQueueException('Mailbox is disabled.', 409);
        }
        $options ??= new EnqueueOptions;
        $maxAttempts = $options->maxAttempts ?? (int) config('genai.mcp.max_attempts', 3);
        if (! preg_match('/^[A-Za-z0-9._-]{1,80}$/', $options->queue)) {
            throw new McpQueueException('Queue name is invalid.', 422);
        }
        if ($options->idempotencyKey !== null && ($options->idempotencyKey === '' || strlen($options->idempotencyKey) > 191)) {
            throw new McpQueueException('Enqueue idempotency key is invalid.', 422);
        }
        if ($options->priority < -2147483648 || $options->priority > 2147483647) {
            throw new McpQueueException('Priority is outside the supported integer range.', 422);
        }
        if ($maxAttempts < 1 || $maxAttempts > 100) {
            throw new McpQueueException('maxAttempts must be between 1 and 100.', 422);
        }
        if ($options->expiresAt !== null && $options->expiresAt <= ($options->availableAt ?? now())) {
            throw new McpQueueException('expiresAt must be later than availableAt.', 422);
        }

        $raw = $payload->toArray();
        foreach ($raw['tools'] as $tool) {
            $this->schemas->assertPortable($tool['input_schema']);
        }
        $this->assertPayloadBounds($raw, $options->metadata);
        $work = [
            'payload' => $raw, 'queue' => $options->queue, 'priority' => $options->priority,
            'available_at' => $options->availableAt?->format(DATE_ATOM), 'expires_at' => $options->expiresAt?->format(DATE_ATOM),
            'max_attempts' => $maxAttempts, 'metadata' => $options->metadata,
        ];
        $enqueueHash = hash('sha256', $this->canonicalJson($work));
        // Work enqueued before nested objects were canonicalized carries the
        // older digest, and repeating it must still replay rather than look
        // like a different request under the same key.
        $enqueueHashes = [$enqueueHash, hash('sha256', $this->legacyCanonicalJson($work))];

        $requestId = (string) Str::uuid();
        try {
            return $this->db->connection()->transaction(function () use ($mailbox, $raw, $options, $maxAttempts, $enqueueHash, $enqueueHashes, $requestId): McpRequest {
                $mailbox = McpMailbox::query()->lockForUpdate()->find($mailbox->id);
                if ($mailbox === null) {
                    throw new McpQueueException('Mailbox not found.', 404);
                }
                if (! $mailbox->enabled) {
                    throw new McpQueueException('Mailbox is disabled.', 409);
                }
                if ($options->idempotencyKey !== null) {
                    $existing = McpRequest::query()->where('mailbox_id', $mailbox->id)
                        ->where('idempotency_key', $options->idempotencyKey)->lockForUpdate()->first();
                    if ($existing !== null) {
                        if (! $this->matchesAny((string) $existing->enqueue_hash, $enqueueHashes)) {
                            throw new McpQueueException('Idempotency key was already used for different work.', 409);
                        }

                        return $existing;
                    }
                }

                $request = McpRequest::query()->create([
                    'id' => $requestId, 'mailbox_id' => $mailbox->id, 'queue' => $options->queue,
                    'status' => McpRequestStatus::Pending, 'priority' => $options->priority,
                    'payload' => [], 'metadata' => $options->metadata,
                    'idempotency_key' => $options->idempotencyKey,
                    'enqueue_hash' => $enqueueHash,
                    'available_at' => $options->availableAt ?? now(), 'expires_at' => $options->expiresAt,
                    'max_attempts' => $maxAttempts,
                ]);
                $request->payload = $this->materializeAttachments($request, $raw);
                $request->save();
                $this->db->connection()->afterCommit(fn () => event(new McpRequestQueued($request->id)));

                return $request->fresh(['attachments']);
            });
        } catch (Throwable $exception) {
            try {
                $rolledBack = ! McpRequest::query()->whereKey($requestId)->exists();
            } catch (Throwable) {
                // If database state cannot be established, preserving bytes is safer than
                // deleting attachments that may already belong to a committed request.
                $rolledBack = false;
            }
            if ($rolledBack) {
                Storage::disk((string) config('genai.mcp.attachments.disk', 'local'))->deleteDirectory('genai-mcp/'.$requestId);
            }
            throw $exception;
        }
    }

    /** @return array<string, int> */
    public function status(ExecutionContext $context, ?string $queue = null): array
    {
        $this->assertQueueFilter($queue);

        return $this->db->connection()->transaction(function () use ($context, $queue): array {
            $this->expireRequests($context, $queue, 'genai:read');
            $counts = collect(McpRequestStatus::cases())->mapWithKeys(fn ($case) => [$case->value => 0])->all();
            McpRequest::query()->with('mailbox')->whereIn('mailbox_id', $context->mailboxIds)
                ->when($queue !== null, fn ($query) => $query->where('queue', $queue))
                ->lazyById()->each(function (McpRequest $request) use ($context, &$counts): void {
                    if ($this->access->authorize($context, $request->mailbox, 'genai:read', $request)) {
                        $counts[$request->status->value]++;
                    }
                });

            return $counts;
        });
    }

    /** @return array<string, mixed>|null */
    public function claim(ExecutionContext $context, ?string $queue = null, ?string $idempotencyKey = null): ?array
    {
        $this->assertQueueFilter($queue);
        if ($idempotencyKey !== null && (strlen($idempotencyKey) > 191 || $idempotencyKey === '')) {
            throw new McpQueueException('Claim idempotency key is invalid.', 422);
        }

        // Two first uses of one key can both see no receipt and then collide on
        // the unique index. The loser rolls back and retries, where the winning
        // receipt is now visible and replays, so an idempotent claim never
        // surfaces a database error.
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->attemptClaim($context, $queue, $idempotencyKey);
            } catch (UniqueConstraintViolationException $e) {
                if ($idempotencyKey === null || $attempt > 0) {
                    throw $e;
                }
            } catch (Throwable $e) {
                // MySQL can pick either racer as the deadlock victim instead of
                // failing the insert, and Laravel reports that as a DeadlockException
                // rather than a query exception, so match on the cause.
                if ($idempotencyKey === null || $attempt > 0 || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The envelope for a live receipt under this key, or null when there is
     * none to replay. `$discardStale` deletes a receipt that can no longer be
     * replayed, which is only correct before this call claims for itself.
     *
     * @return array<string, mixed>|null
     */
    private function replayReceipt(ExecutionContext $context, ?string $queue, string $idempotencyKey, bool $discardStale = false): ?array
    {
        $receipt = McpClaimReceipt::query()->where('principal_key', $context->principalKey)
            ->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
        if ($receipt !== null && $receipt->expires_at->isFuture()) {
            if ($receipt->queue_filter !== $queue) {
                throw new McpQueueException('Claim idempotency key was already used with a different queue filter.', 409);
            }
            $request = McpRequest::query()->with(['attachments', 'mailbox'])->find($receipt->request_id);
            if ($request?->status === McpRequestStatus::Leased && $request->lease_expires_at?->isFuture()
                && $this->access->authorize($context, $request->mailbox, 'genai:work', $request)) {
                return $this->envelope($request, $this->leaseTokens->forReceipt($receipt));
            }
        }
        if ($discardStale) {
            $receipt?->delete();
        }

        return null;
    }

    /**
     * Every submitted tool call carries an id, so multiple or repeated calls can
     * be correlated through assistantMessage() and toolResultFor(). An executor's
     * own id is kept; otherwise the id is derived from the request and the call's
     * position, which keeps an idempotent replay byte-identical.
     *
     * @param  mixed  $calls
     * @return mixed
     */
    private function identifiedToolCalls(string $requestId, $calls)
    {
        if (! is_array($calls)) {
            return $calls;
        }
        $seen = [];
        foreach ($calls as $index => $call) {
            if (! is_array($call) || ! is_int($index)) {
                return $calls;
            }
            if (array_key_exists('id', $call)) {
                // A supplied id is left exactly as sent, so a malformed one
                // fails the advertised schema instead of being replaced.
                $id = $call['id'];
                if (! is_string($id) || $id === '') {
                    continue;
                }
            } else {
                $id = 'genai_'.substr(hash('sha256', $requestId.'|'.$index.'|'.(string) ($call['name'] ?? '')), 0, 24);
            }
            if (isset($seen[$id])) {
                throw new McpQueueException('Tool call ids must be unique within a completion.', 422);
            }
            $seen[$id] = true;
            $calls[$index] = ['id' => $id] + $call;
        }

        return $calls;
    }

    /** @return array<string, mixed>|null */
    private function attemptClaim(ExecutionContext $context, ?string $queue, ?string $idempotencyKey): ?array
    {
        return $this->db->connection()->transaction(function () use ($context, $queue, $idempotencyKey): ?array {
            $this->expireRequests($context, $queue, 'genai:work');
            $this->failExhaustedLeases($context, $queue);
            if ($idempotencyKey !== null) {
                $replay = $this->replayReceipt($context, $queue, $idempotencyKey, true);
                if ($replay !== null) {
                    return $replay;
                }
            }

            $request = null;
            for ($page = 1; $request === null; $page++) {
                $candidates = McpRequest::query()->with(['mailbox', 'attachments'])
                    ->whereIn('mailbox_id', $context->mailboxIds)
                    ->when($queue !== null, fn ($q) => $q->where('queue', $queue))
                    ->where('available_at', '<=', now())
                    ->where(fn ($q) => $q->where('status', McpRequestStatus::Pending->value)
                        ->orWhere(fn ($q) => $q->where('status', McpRequestStatus::Leased->value)->where('lease_expires_at', '<=', now())))
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->whereColumn('attempt_count', '<', 'max_attempts')
                    ->orderByDesc('priority')->orderBy('available_at')->orderBy('created_at')->orderBy('id')
                    ->lockForUpdate()->forPage($page, 25)->get();
                $request = $candidates->first(fn (McpRequest $item): bool => $this->access->authorize($context, $item->mailbox, 'genai:work', $item));
                if ($candidates->count() < 25) {
                    break;
                }
            }
            if ($request === null) {
                // A concurrent first use of the same key may have taken the only
                // eligible request while this call waited on its row lock, so the
                // race ends in no candidate rather than a unique violation.
                return $idempotencyKey === null ? null : $this->replayReceipt($context, $queue, $idempotencyKey);
            }

            $receipt = null;
            if ($idempotencyKey !== null) {
                $receipt = new McpClaimReceipt([
                    'id' => (string) Str::uuid(), 'request_id' => $request->id, 'mailbox_id' => $request->mailbox_id,
                    'principal_key' => $context->principalKey, 'idempotency_key' => $idempotencyKey,
                    'queue_filter' => $queue,
                ]);
            }
            $plain = $receipt === null ? $this->leaseTokens->random() : $this->leaseTokens->forReceipt($receipt);
            $leaseSeconds = (int) config('genai.mcp.lease.seconds', 900);
            $leaseExpiresAt = now()->addSeconds($leaseSeconds);
            if ($request->expires_at !== null && $leaseExpiresAt->greaterThan($request->expires_at)) {
                $leaseExpiresAt = $request->expires_at;
            }
            $request->forceFill([
                'status' => McpRequestStatus::Leased, 'attempt_count' => $request->attempt_count + 1,
                'leased_at' => now(), 'lease_expires_at' => $leaseExpiresAt,
                'lease_token_hash' => hash('sha256', $plain), 'lease_principal' => $context->principalKey,
            ])->save();
            if ($idempotencyKey !== null) {
                $receipt->expires_at = $request->lease_expires_at;
                $receipt->save();
            }
            $this->db->connection()->afterCommit(fn () => event(new McpRequestClaimed($request->id)));

            return $this->envelope($request, $plain);
        });
    }

    /** @return array<string, mixed> */
    public function renew(ExecutionContext $context, string $requestId, string $leaseToken): array
    {
        return $this->db->connection()->transaction(function () use ($context, $requestId, $leaseToken): array {
            $request = $this->leasedRequest($context, $requestId, $leaseToken);
            $maximum = $request->leased_at->addSeconds((int) config('genai.mcp.lease.max_total_seconds', 3600));
            $next = now()->addSeconds((int) config('genai.mcp.lease.seconds', 900));
            if ($next->greaterThan($maximum)) {
                $next = $maximum;
            }
            if ($request->expires_at !== null && $next->greaterThan($request->expires_at)) {
                $next = $request->expires_at;
            }
            if ($next->isPast()) {
                throw new McpQueueException('Lease can no longer be renewed.', 410);
            }
            $request->lease_expires_at = $next;
            $request->save();
            // Only the receipt that derives the token being renewed: extending
            // every receipt for this request would resurrect a key from an
            // earlier claim, whose derived token no longer opens this lease.
            $receipts = McpClaimReceipt::query()
                ->where('request_id', $request->id)
                ->where('principal_key', $context->principalKey)
                ->get();
            foreach ($receipts as $receipt) {
                if (hash_equals($leaseToken, $this->leaseTokens->forReceipt($receipt)) && $receipt->expires_at->lessThan($next)) {
                    $receipt->forceFill(['expires_at' => $next])->save();
                    break;
                }
            }

            return $this->envelope($request->load('attachments'), $leaseToken);
        });
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $executor
     * @return array<string, mixed>
     */
    public function complete(ExecutionContext $context, string $requestId, string $leaseToken, array $response, array $executor = []): array
    {
        // Refuse a principal without work access before validating or hashing
        // its payload; the locked check in the transaction stays authoritative.
        $this->findAuthorized($context, $requestId, 'genai:work');
        if (array_diff(array_keys($response), ['text', 'tool_calls']) !== []) {
            throw new McpQueueException('Unknown response fields are not allowed.', 422);
        }
        if (array_diff(array_keys($executor), ['client', 'model']) !== []) {
            throw new McpQueueException('Unknown executor fields are not allowed.', 422);
        }
        foreach ($executor as $value) {
            if (! is_string($value)) {
                throw new McpQueueException('Executor metadata values must be strings.', 422);
            }
        }
        $submitted = ['text' => $response['text'] ?? '', 'tool_calls' => $response['tool_calls'] ?? []];
        $response = ['text' => $submitted['text'], 'tool_calls' => $this->identifiedToolCalls($requestId, $submitted['tool_calls'])];
        $hashes = $this->completionHashes($submitted, $response, $executor);
        $hash = $hashes[0];

        return $this->db->connection()->transaction(function () use ($context, $requestId, $leaseToken, $response, $executor, $hash, $hashes): array {
            $request = $this->authorizedRequest($context, $requestId, 'genai:work', true);
            if ($request->status === McpRequestStatus::Completed) {
                $stored = (string) $request->completion_hash;
                if ($this->matchesAny($stored, $hashes)
                    && hash_equals((string) $request->completion_lease_hash, hash('sha256', $leaseToken))
                    && $request->completion_principal === $context->principalKey) {
                    return $this->receipt($request);
                }
                throw new McpQueueException('Request was already completed with different data.', 409);
            }
            $this->assertLiveLease($request, $context, $leaseToken);
            $this->schemas->validate($response, $this->executionPayload($request));
            $receiptId = (string) Str::uuid();
            $result = ['text' => $response['text'], 'tool_calls' => $response['tool_calls']];
            $executor = $this->sanitizeExecutor($executor);
            if ($executor !== []) {
                $result['executor'] = $executor;
            }
            $request->forceFill([
                'status' => McpRequestStatus::Completed, 'result' => $result, 'completed_at' => now(),
                'completion_hash' => $hash, 'completion_lease_hash' => hash('sha256', $leaseToken),
                'completion_principal' => $context->principalKey, 'completion_receipt_id' => $receiptId,
                'lease_token_hash' => null, 'lease_expires_at' => null,
            ])->save();
            McpDelivery::query()->create([
                'request_id' => $request->id, 'type' => 'completed',
                'payload' => ['receipt_id' => $receiptId, 'result' => $result], 'available_at' => now(),
            ]);
            $this->db->connection()->afterCommit(fn () => event(new McpRequestCompleted($request->id, $receiptId)));

            return $this->receipt($request);
        });
    }

    /** @return array<string, mixed> */
    public function fail(ExecutionContext $context, string $requestId, string $leaseToken, string $code, string $message, bool $retryable): array
    {
        return $this->db->connection()->transaction(function () use ($context, $requestId, $leaseToken, $code, $message, $retryable): array {
            $request = $this->leasedRequest($context, $requestId, $leaseToken);
            $terminal = ! $retryable || $request->attempt_count >= $request->max_attempts;
            $error = ['code' => Str::limit(preg_replace('/[^A-Za-z0-9._-]/', '_', $code) ?: 'executor_error', 80, ''), 'message' => Str::limit($message, 1000)];
            $request->forceFill([
                'status' => $terminal ? McpRequestStatus::Failed : McpRequestStatus::Pending,
                'error' => $error, 'failed_at' => $terminal ? now() : null,
                'available_at' => $terminal ? $request->available_at : now()->addSeconds($this->backoffSeconds($request->attempt_count)),
                'lease_token_hash' => null, 'lease_expires_at' => null, 'lease_principal' => null,
            ])->save();
            if ($terminal) {
                McpDelivery::query()->create(['request_id' => $request->id, 'type' => 'failed', 'payload' => ['error' => $error], 'available_at' => now()]);
            }
            $this->db->connection()->afterCommit(fn () => event(new McpRequestFailed($request->id, $terminal)));

            return ['request_id' => $request->id, 'status' => $request->status->value, 'retry_at' => $terminal ? null : $request->available_at->toIso8601String()];
        });
    }

    public function findAuthorized(ExecutionContext $context, string $requestId, string $ability = 'genai:read'): McpRequest
    {
        return $this->authorizedRequest($context, $requestId, $ability, false);
    }

    /**
     * The supported way to tear a mailbox down. The caller is responsible for
     * authorizing its own mailbox/domain job, as with cancellation.
     *
     * Removing the row cascades its requests and attachments away, and those
     * rows are the only record of the objects this package wrote to disk, so
     * the owned bytes go first. Host-owned attachments are left alone: the
     * package holds an opaque reference to those and the host still owns the
     * evidence behind it.
     */
    public function purgeMailbox(McpMailbox|string $mailbox): void
    {
        $mailbox = is_string($mailbox) ? McpMailbox::query()->findOrFail($mailbox) : $mailbox;
        $mailbox->delete();
    }

    /**
     * Delete every object this package wrote to disk for a mailbox.
     *
     * The mailbox is disabled first so nothing new is enqueued into it while
     * its bytes are being removed. A storage failure throws with every row
     * still in place, so a transient error leaves a retryable teardown rather
     * than bytes no row points at any more. Called for you when a mailbox is
     * deleted through Eloquent; call it directly to clear the bytes without
     * removing the mailbox.
     */
    public function discardOwnedObjects(McpMailbox $mailbox): void
    {
        $this->db->connection()->transaction(function () use ($mailbox): void {
            $locked = McpMailbox::query()->lockForUpdate()->find($mailbox->id);
            if ($locked !== null && $locked->enabled) {
                $locked->forceFill(['enabled' => false])->save();
            }
        });

        McpAttachment::query()
            ->where('package_owned', true)->whereNotNull('disk')->whereNotNull('path')
            ->whereIn('request_id', McpRequest::query()->select('id')->where('mailbox_id', $mailbox->id))
            ->eachById(function (McpAttachment $attachment): void {
                try {
                    $deleted = Storage::disk((string) $attachment->disk)->delete((string) $attachment->path);
                } catch (Throwable $exception) {
                    throw new McpQueueException('Mailbox storage could not be cleared: '.$exception->getMessage(), 503);
                }
                if (! $deleted) {
                    throw new McpQueueException('Mailbox storage could not be cleared.', 503);
                }
            });
    }

    /** Producer-side cancellation. The caller is responsible for authorizing its mailbox/domain job. */
    public function cancel(McpRequest|string $request): McpRequest
    {
        return $this->db->connection()->transaction(function () use ($request): McpRequest {
            $request = McpRequest::query()->lockForUpdate()->findOrFail(is_string($request) ? $request : $request->id);
            if (in_array($request->status, [McpRequestStatus::Completed, McpRequestStatus::Failed, McpRequestStatus::Expired], true)) {
                throw new McpQueueException('Terminal requests cannot be cancelled.', 409);
            }
            if ($request->status !== McpRequestStatus::Cancelled) {
                $request->forceFill(['status' => McpRequestStatus::Cancelled, 'lease_token_hash' => null, 'lease_expires_at' => null])->save();
                $this->db->connection()->afterCommit(fn () => event(new McpRequestCancelled($request->id)));
            }

            return $request;
        });
    }

    /** @return array<string, mixed> */
    public function publicStatus(McpRequest $request): array
    {
        return ['id' => $request->id, 'queue' => $request->queue, 'status' => $request->status->value,
            'attempt_count' => $request->attempt_count, 'max_attempts' => $request->max_attempts,
            'available_at' => $request->available_at->toIso8601String(), 'lease_expires_at' => $request->lease_expires_at?->toIso8601String(),
            'completed_at' => $request->completed_at?->toIso8601String(), 'failed_at' => $request->failed_at?->toIso8601String(),
            'receipt' => $request->status === McpRequestStatus::Completed ? $this->receipt($request) : null];
    }

    private function authorizedRequest(ExecutionContext $context, string $id, string $ability, bool $lock): McpRequest
    {
        $query = McpRequest::query()->with('mailbox')->whereIn('mailbox_id', $context->mailboxIds)->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $request = $query->first();
        if ($request === null) {
            throw new McpQueueException('Request not found.', 404);
        }
        if (! $this->access->authorize($context, $request->mailbox, $ability, $request)) {
            throw new McpQueueException('Forbidden.', 403);
        }

        return $request;
    }

    /**
     * Retire request-level deadlines the caller is already entitled to act on.
     * The ability is the one that caller is exercising — reading a queue's
     * counts, or claiming from it — so a work-only executor reaches the same
     * terminal state as a caller that also holds read. Mailbox isolation is
     * unchanged: only requests this context can act on are touched.
     */
    private function expireRequests(ExecutionContext $context, ?string $queue, string $ability): void
    {
        $requests = McpRequest::query()->with('mailbox')->whereIn('mailbox_id', $context->mailboxIds)
            ->when($queue !== null, fn ($query) => $query->where('queue', $queue))
            ->whereIn('status', [McpRequestStatus::Pending->value, McpRequestStatus::Leased->value])
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())->lockForUpdate()->get();
        foreach ($requests as $request) {
            if (! $this->access->authorize($context, $request->mailbox, $ability, $request)) {
                continue;
            }
            $request->forceFill([
                'status' => McpRequestStatus::Expired,
                'lease_token_hash' => null,
                'lease_expires_at' => null,
                'lease_principal' => null,
            ])->save();
            $this->db->connection()->afterCommit(fn () => event(new McpRequestExpired($request->id)));
        }
    }

    private function failExhaustedLeases(ExecutionContext $context, ?string $queue): void
    {
        $requests = McpRequest::query()->with('mailbox')->whereIn('mailbox_id', $context->mailboxIds)
            ->when($queue !== null, fn ($query) => $query->where('queue', $queue))
            ->where('status', McpRequestStatus::Leased->value)->where('lease_expires_at', '<=', now())
            ->whereColumn('attempt_count', '>=', 'max_attempts')->lockForUpdate()->limit(25)->get();
        foreach ($requests as $request) {
            if (! $this->access->authorize($context, $request->mailbox, 'genai:work', $request)) {
                continue;
            }
            $error = ['code' => 'attempts_exhausted', 'message' => 'The final executor lease expired.'];
            $request->forceFill(['status' => McpRequestStatus::Failed, 'failed_at' => now(), 'error' => $error,
                'lease_token_hash' => null, 'lease_expires_at' => null, 'lease_principal' => null])->save();
            McpDelivery::query()->firstOrCreate(['request_id' => $request->id, 'type' => 'failed'], ['payload' => ['error' => $error], 'available_at' => now()]);
            $this->db->connection()->afterCommit(fn () => event(new McpRequestFailed($request->id, true)));
        }
    }

    private function leasedRequest(ExecutionContext $context, string $id, string $token): McpRequest
    {
        $request = $this->authorizedRequest($context, $id, 'genai:work', true);
        $this->assertLiveLease($request, $context, $token);

        return $request;
    }

    private function assertLiveLease(McpRequest $request, ExecutionContext $context, string $token): void
    {
        if ($request->expires_at?->isPast() || $request->status === McpRequestStatus::Expired) {
            throw new McpQueueException('Request has expired.', 410);
        }
        if ($request->status !== McpRequestStatus::Leased || $request->lease_expires_at?->isPast()
            || $request->lease_principal !== $context->principalKey
            || ! hash_equals((string) $request->lease_token_hash, hash('sha256', $token))) {
            throw new McpQueueException('Lease is stale, expired, or belongs to another executor.', 409);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     */
    private function assertPayloadBounds(array $payload, array $metadata): void
    {
        $bytes = strlen(json_encode(['payload' => $payload, 'metadata' => $metadata], JSON_THROW_ON_ERROR));
        if ($bytes > (int) config('genai.mcp.limits.max_enqueue_json_bytes', 2097152)) {
            throw new McpQueueException('Request manifest exceeds the configured limit.', 413);
        }
        $tools = $payload['tools'] ?? [];
        if (count($tools) > (int) config('genai.mcp.limits.max_tool_calls', 16)) {
            throw new McpQueueException('Too many tool definitions.', 413);
        }
        $names = array_column($tools, 'name');
        foreach ($names as $name) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $name)) {
                throw new McpQueueException('Tool names must be portable identifiers of at most 128 characters.', 422);
            }
        }
        if (count($names) !== count(array_unique($names))) {
            throw new McpQueueException('Tool names must be unique.', 422);
        }
        if (($payload['tool_choice']['type'] ?? null) === 'tool' && ! in_array($payload['tool_choice']['name'] ?? null, $names, true)) {
            throw new McpQueueException('The forced tool choice is not defined.', 422);
        }
        $inputCharacters = mb_strlen((string) ($payload['system'] ?? ''));
        foreach ($payload['messages'] ?? [] as $message) {
            if (! in_array($message['role'] ?? null, ['user', 'assistant'], true)
                || ! isset($message['content']) || ! is_array($message['content']) || ! array_is_list($message['content'])) {
                throw new McpQueueException('Messages must have a portable user/assistant role and a content-block list.', 422);
            }
            foreach ($message['content'] as $block) {
                if (! is_array($block) || ! in_array($block['type'] ?? null, ['text', 'inline_attachment', 'stored_attachment', 'tool_call', 'tool_result'], true)) {
                    throw new McpQueueException('Message contains an unsupported content block.', 422);
                }
                if ($block['type'] === 'text') {
                    if (! is_string($block['text'] ?? null)) {
                        throw new McpQueueException('Text content blocks require text.', 422);
                    }
                    $inputCharacters += mb_strlen($block['text']);
                }
            }
        }
        if ($inputCharacters > (int) config('genai.mcp.limits.max_input_text_chars', 500000)) {
            throw new McpQueueException('Request text exceeds the configured limit.', 413);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function materializeAttachments(McpRequest $request, array $payload): array
    {
        $count = 0;
        foreach ($payload['messages'] as &$message) {
            foreach ($message['content'] as &$block) {
                if (! in_array($block['type'], ['inline_attachment', 'stored_attachment'], true)) {
                    continue;
                }
                if (++$count > (int) config('genai.mcp.limits.max_attachments', 20)) {
                    throw new McpQueueException('Too many attachments.', 413);
                }
                $id = (string) Str::uuid();
                if ($block['type'] === 'inline_attachment') {
                    $bytes = base64_decode((string) $block['base64'], true);
                    if ($bytes === false) {
                        throw new McpQueueException('Attachment base64 is invalid.', 422);
                    }
                    $this->assertAttachmentSize(strlen($bytes));
                    $disk = (string) config('genai.mcp.attachments.disk', 'local');
                    $path = 'genai-mcp/'.$request->id.'/'.$id;
                    if (! Storage::disk($disk)->put($path, $bytes)) {
                        throw new McpQueueException('Attachment storage write failed.', 503);
                    }
                    $attachment = new StoredAttachment((string) ($block['name'] ?? 'attachment-'.$id), (string) $block['mime_type'], strlen($bytes), hash('sha256', $bytes), $disk, $path, packageOwned: true);
                } else {
                    /** @var StoredAttachment $attachment */
                    $attachment = $block['attachment'];
                    $this->assertAttachmentSize($attachment->size);
                }
                McpAttachment::query()->create([
                    'id' => $id, 'request_id' => $request->id, 'disk' => $attachment->disk, 'path' => $attachment->path,
                    'host_reference' => $attachment->hostReference, 'name' => Str::limit(basename($attachment->name), 255, ''),
                    'mime_type' => $attachment->mimeType, 'size' => $attachment->size, 'sha256' => $attachment->sha256,
                    'package_owned' => $attachment->packageOwned,
                ]);
                $block = ['type' => 'attachment', 'attachment_id' => $id];
            }
        }
        unset($message, $block);

        return $payload;
    }

    private function assertAttachmentSize(int $size): void
    {
        if ($size < 0 || $size > (int) config('genai.mcp.limits.max_attachment_bytes', 104857600)) {
            throw new McpQueueException('Attachment exceeds the configured limit.', 413);
        }
    }

    private function assertQueueFilter(?string $queue): void
    {
        if ($queue !== null && ! preg_match('/^[A-Za-z0-9._-]{1,80}$/', $queue)) {
            throw new McpQueueException('Queue name is invalid.', 422);
        }
    }

    /**
     * The public Eloquent array cast collapses {} into []. Read only the
     * tool definitions with JSON kinds intact for both claim and completion.
     * Never rewrite a stored request or change its idempotency hash here.
     *
     * @return array<string, mixed>
     */
    private function executionPayload(McpRequest $request): array
    {
        $payload = $request->payload;
        if ($payload['tools'] !== []) {
            $stored = json_decode($request->getRawOriginal('payload'), false, 512, JSON_THROW_ON_ERROR);
            $payload['tools'] = Json::preserveShape($stored->tools);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function envelope(McpRequest $request, string $plain): array
    {
        $expires = $request->lease_expires_at;
        $payload = $this->executionPayload($request);

        $envelope = ['empty' => false, 'request' => [
            'id' => $request->id, 'queue' => $request->queue, 'attempt' => $request->attempt_count,
            'lease_token' => $plain, 'lease_expires_at' => $expires->toIso8601String(),
            'input' => ['system' => $payload['system'], 'messages' => $this->wireMessages($payload['messages'])],
            'attachments' => $request->attachments->map(fn (McpAttachment $attachment): array => [
                'id' => $attachment->id, 'name' => $attachment->name, 'mime_type' => $attachment->mime_type,
                'size' => $attachment->size, 'sha256' => $attachment->sha256,
                'download_url' => URL::temporarySignedRoute('genai.mcp.attachments.show', $expires, [
                    'requestId' => $request->id, 'attachmentId' => $attachment->id, 'attempt' => $request->attempt_count,
                ]),
            ])->values()->all(),
            // Older payloads can still have [] in schema map positions.
            'tools' => array_map(static fn (array $tool): array => array_replace($tool, [
                'input_schema' => SchemaTraversal::normalize($tool['input_schema']),
            ]), $payload['tools']),
            'tool_choice' => $payload['tool_choice'],
            'submission_schema' => $this->schemas->forPayload($payload),
        ]];
        if (strlen(json_encode($envelope, JSON_THROW_ON_ERROR)) > (int) config('genai.mcp.limits.max_claim_json_bytes', 3145728)) {
            throw new McpQueueException('Claim envelope exceeds the configured limit.', 413);
        }

        return $envelope;
    }

    /** @return array<string, mixed> */
    private function receipt(McpRequest $request): array
    {
        $result = $request->result;
        // A result stored before tool-call ids existed still has to satisfy the
        // receipt schema that now requires them, and a no-argument call has to
        // regain the object shape its input schema declares.
        if (is_array($result) && ($result['tool_calls'] ?? []) !== []) {
            $result['tool_calls'] = $this->wireToolInputs($this->identifiedToolCalls($request->id, $result['tool_calls']));
        }

        return ['request_id' => $request->id, 'status' => 'completed', 'receipt_id' => $request->completion_receipt_id, 'result' => $result];
    }

    /**
     * The same restoration for the tool calls of a stored completion, so a
     * receipt — first answer and idempotent replay alike — reports the empty
     * input its tool declared rather than the empty list Eloquent read back.
     *
     * @param  mixed  $calls
     * @return mixed
     */
    private function wireToolInputs($calls)
    {
        if (! is_array($calls)) {
            return $calls;
        }
        foreach ($calls as $index => $call) {
            if (is_array($call) && ($call['input'] ?? null) === []) {
                $calls[$index]['input'] = new \stdClass;
            }
        }

        return $calls;
    }

    /**
     * Eloquent's array JSON cast cannot distinguish an empty JSON object from an
     * empty array. Tool-call inputs are defined as objects, so restore that wire
     * shape when a stored no-argument call is claimed.
     *
     * @param  list<array{role: string, content: list<array<string, mixed>>}>  $messages
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    private function wireMessages(array $messages): array
    {
        foreach ($messages as &$message) {
            foreach ($message['content'] as &$block) {
                if (($block['type'] ?? null) === 'tool_call' && ($block['input'] ?? null) === []) {
                    $block['input'] = new \stdClass;
                }
            }
            unset($block);
        }
        unset($message);

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $executor
     * @return array<string, string>
     */
    private function sanitizeExecutor(array $executor): array
    {
        return array_filter(['client' => Str::limit((string) ($executor['client'] ?? ''), 100, ''), 'model' => Str::limit((string) ($executor['model'] ?? ''), 191, '')]);
    }

    private function backoffSeconds(int $attempt): int
    {
        $configured = array_values(array_filter(config('genai.mcp.retry_backoff_seconds', [60, 300, 1800]), 'is_int'));
        if ($configured === []) {
            return 60;
        }

        return max(1, min(86400, $configured[min(max(0, $attempt - 1), count($configured) - 1)]));
    }

    /**
     * The digest stored for a completion, followed by the historical encodings
     * an already-committed completion can still present on replay: one hashed
     * before tool-call ids existed, and one hashed before nested objects were
     * canonicalized. A replay matching any of them is the same completion.
     *
     * @param  array<string, mixed>  $submitted
     * @param  array<string, mixed>  $identified
     * @param  array<string, mixed>  $executor
     * @return non-empty-list<string>
     */
    private function completionHashes(array $submitted, array $identified, array $executor): array
    {
        $digest = fn (array $response, bool $legacy): string => hash('sha256', $legacy
            ? $this->legacyCanonicalJson(['response' => $response, 'executor' => $executor])
            : $this->canonicalJson(['response' => $response, 'executor' => $executor]));

        return array_values(array_unique([
            $digest($identified, false),
            $digest($submitted, false),
            $digest($identified, true),
            $digest($submitted, true),
        ]));
    }

    /**
     * Whether a stored digest is any of the ones this call accepts. Every
     * candidate is compared so the answer does not leak which one matched.
     *
     * @param  non-empty-list<string>  $candidates
     */
    private function matchesAny(string $stored, array $candidates): bool
    {
        $matched = false;
        foreach ($candidates as $candidate) {
            $matched = hash_equals($stored, $candidate) || $matched;
        }

        return $matched;
    }

    /** @param array<string, mixed> $data */
    private function canonicalJson(array $data): string
    {
        return json_encode($this->canonicalize($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Object members are ordered like array keys, so two payloads that differ
     * only in how their transport ordered a nested object hash the same. A
     * decoded object stays an object rather than becoming a property map, so an
     * empty one still encodes as `{}` and a numeric-keyed one never collapses
     * into a JSON array and collides with a genuine list.
     */
    private function canonicalize(mixed $value): mixed
    {
        if (is_object($value)) {
            $properties = get_object_vars($value);
            ksort($properties);

            return (object) array_map($this->canonicalize(...), $properties);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonicalize(...), $value);
    }

    /**
     * The encoding used before nested objects were canonicalized, where object
     * members kept the order their transport sent them in. Kept only so work
     * hashed under it still replays instead of answering 409.
     *
     * @param  array<string, mixed>  $data
     */
    private function legacyCanonicalJson(array $data): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode($sort($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
