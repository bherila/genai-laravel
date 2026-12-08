<?php

namespace Bherila\GenAiLaravel\Credentials;

/**
 * Per-request Meta Model API credentials.
 *
 * Everything not supplied here (base URL, max tokens, reasoning effort, timeout)
 * still comes from `genai.providers.meta`.
 */
final class MetaCredentials implements ProviderCredentials
{
    /**
     * @param  string  $apiKey  Meta Model API key for this caller.
     * @param  string|null  $model  Model override; null keeps the configured model.
     */
    public function __construct(
        public readonly string $apiKey,
        public readonly ?string $model = null,
    ) {}

    public function provider(): string
    {
        return 'meta';
    }
}
