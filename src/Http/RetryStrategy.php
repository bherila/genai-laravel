<?php

namespace Bherila\GenAiLaravel\Http;

use Bherila\GenAiLaravel\Exceptions\GenAiException;
use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Single source of truth for HTTP retry behaviour across all GenAI clients.
 *
 * Retries 429 (honoring `Retry-After: <seconds>` when present) and transient
 * 5xx (502/503/504); does not retry 400/401/403/404. After max_attempts the
 * appropriate `GenAi*Exception` is thrown — `GenAiRateLimitException` carries
 * the last server-suggested `retryAfter` so callers can still queue work.
 *
 * A non-retryable response additionally goes through `ProviderErrorClassifier`,
 * which promotes the configuration-class failures — a rejected model id, a
 * rejected credential — to their own `GenAiFatalException` subclasses. Knowing
 * the provider and the configured model is what makes that possible, so a client
 * hands both over with `forProvider()`.
 *
 * `max_attempts` counts the initial request: `max_attempts = 1` disables retry.
 */
class RetryStrategy
{
    /** Statuses that should be retried until the budget is exhausted. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    /** Statuses that should never be retried — they will not change on retry. */
    public const FATAL_STATUSES = [400, 401, 403, 404];

    /**
     * `$provider` and `$modelId` are the only properties here that are not
     * readonly, because `forProvider()` rebinds them on a clone — see there.
     *
     * @param  Closure(int):void|null  $sleeper  Override `usleep()` for tests.
     * @param  string|null  $provider  Provider slug (`anthropic`, `bedrock`, `gemini`, `meta`)
     *                                 whose error vocabulary applies to these responses.
     * @param  string|null  $modelId  Model id the calling client is configured with.
     */
    public function __construct(
        public readonly int $maxAttempts = 3,
        public readonly int $backoffBaseMs = 1000,
        public readonly int $backoffMaxMs = 30_000,
        private readonly ?Closure $sleeper = null,
        private ?string $provider = null,
        private ?string $modelId = null,
    ) {}

    /** Provider slug whose error vocabulary this strategy applies, if bound. */
    public function provider(): ?string
    {
        return $this->provider;
    }

    /** Model id this strategy names on a configuration failure, if bound. */
    public function modelId(): ?string
    {
        return $this->modelId;
    }

    /**
     * Copy of this strategy bound to a provider and model.
     *
     * Retry behaviour is configuration a host owns and may inject, while the
     * provider and model are facts the client owns, so a client binds them to
     * whatever strategy it was handed rather than requiring the host to pass
     * them in.
     *
     * The copy is a `clone`, deliberately, not a freshly constructed `self`: an
     * application may hand a client its own subclass — a different transport,
     * its own instrumentation, a test double — and rebuilding the base class
     * here would discard it, leaving the override silently unused. Cloning keeps
     * the concrete class and every property it added; only the binding differs,
     * and the original instance stays reusable.
     *
     * @return static
     */
    public function forProvider(string $provider, ?string $modelId = null): self
    {
        $bound = clone $this;
        $bound->provider = $provider;
        $bound->modelId = $modelId;

        return $bound;
    }

    /**
     * Build a strategy from `config('genai.retry')`, falling back to defaults.
     */
    public static function fromConfig(): self
    {
        $cfg = function_exists('config') ? (array) config('genai.retry', []) : [];

        return new self(
            maxAttempts: (int) ($cfg['max_attempts'] ?? 3),
            backoffBaseMs: (int) ($cfg['backoff_base_ms'] ?? 1000),
            backoffMaxMs: (int) ($cfg['backoff_max_ms'] ?? 30_000),
        );
    }

    /**
     * Run `$send` with retry. Throws on final failure.
     *
     * @param  callable():Response  $send
     * @param  string  $errorContext  Used in log lines and exception messages
     *                                (e.g. "Anthropic API", "Bedrock list models").
     */
    public function execute(callable $send, string $errorContext, ?Closure $heartbeat = null): Response
    {
        $attempt = 0;
        while (true) {
            $heartbeat?->__invoke();
            $response = $send();
            $heartbeat?->__invoke();
            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $canRetry = $attempt < $this->maxAttempts - 1
                && in_array($status, self::RETRYABLE_STATUSES, true);

            if (! $canRetry) {
                $this->throwFor($response, $errorContext);
            }

            $delay = $this->delayMsFor($response, $attempt);
            do {
                $slice = $heartbeat === null ? $delay : min($delay, 1000);
                $this->sleep($slice);
                $delay -= $slice;
                $heartbeat?->__invoke();
            } while ($delay > 0);
            $attempt++;
        }
    }

    /**
     * Delay before the next retry, in ms.
     *
     * Honors `Retry-After: <seconds>` on 429; otherwise exponential backoff
     * (`backoffBaseMs * 2^attempt`). Always capped at `backoffMaxMs`.
     */
    private function delayMsFor(Response $response, int $attempt): int
    {
        if ($response->status() === 429) {
            $header = $response->header('Retry-After');
            if ($header !== '') {
                return min(((int) $header) * 1000, $this->backoffMaxMs);
            }
        }

        $base = $this->backoffBaseMs * (1 << $attempt);

        return min($base, $this->backoffMaxMs);
    }

    private function sleep(int $ms): void
    {
        if ($ms <= 0) {
            return;
        }
        if ($this->sleeper !== null) {
            ($this->sleeper)($ms);

            return;
        }
        usleep($ms * 1000);
    }

    private function throwFor(Response $response, string $errorContext): never
    {
        $status = $response->status();
        $body = $response->body();

        Log::error("{$errorContext} request failed", [
            'status' => $status,
            'body' => $body,
        ]);

        if ($status === 429) {
            $header = $response->header('Retry-After');
            $retryAfter = $header !== '' ? (int) $header : null;
            throw new GenAiRateLimitException("{$errorContext} rate limit exceeded.", $retryAfter);
        }
        if (in_array($status, self::FATAL_STATUSES, true)) {
            $message = "{$errorContext} error: {$body}";

            throw ProviderErrorClassifier::classify(
                status: $status,
                body: $body,
                message: $message,
                provider: $this->provider,
                modelId: $this->modelId,
                errorTypeHeader: $response->header('x-amzn-errortype'),
            ) ?? new GenAiFatalException($message);
        }
        throw new GenAiException("{$errorContext} error {$status}: {$body}");
    }
}
