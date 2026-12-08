<?php

namespace Bherila\GenAiLaravel\Clients;

use Bherila\GenAiLaravel\FileConversion\ConversionLimits;
use Bherila\GenAiLaravel\Http\RetryStrategy;

/**
 * Meta's Model API (https://dev.meta.ai/docs), through its Chat Completions
 * endpoint. The successor to the Llama API; it serves Meta's current models
 * (Muse Spark, Ember, Wonder), which are not on Amazon Bedrock.
 *
 * What differs from the Chat Completions defaults, per Meta's docs:
 *  - `tool_choice` accepts only `"auto"`: `none`, `required` and a named function
 *    are each a 400. A forced choice is served by naming the tool in the system
 *    prompt; ToolChoice::none() leaves the tools out of the request.
 *  - A 504 `gateway_timeout` is not to be retried unchanged.
 *  - At most 50 images per request; a PDF's page images count toward them.
 *
 * Models whose id ends in `-contributor` are priced far lower because Meta
 * trains on what is sent to them. Never point an application at one without
 * the data owner's agreement.
 *
 * Config keys (all under genai.providers.meta):
 *   api_key          — Model API key (Authorization: Bearer)
 *   model            — e.g. "muse-spark-1.3" (default)
 *   base_url         — default "https://api.meta.ai/v1"
 *   max_tokens       — `max_completion_tokens`; unset leaves it to Meta
 *   reasoning_effort — minimal … max; unset leaves Meta's per-model default
 *   timeout          — HTTP timeout in seconds (default: 240)
 */
class MetaClient extends ChatCompletionsClient
{
    public const DEFAULT_BASE_URL = 'https://api.meta.ai/v1';

    public const DEFAULT_MODEL = 'muse-spark-1.3';

    /** 50 MB of inline media per request (https://dev.meta.ai/docs/file-handling). */
    private const INLINE_MEDIA_BYTES = 50_000_000;

    public function __construct(
        string $apiKey,
        string $model = self::DEFAULT_MODEL,
        ?int $maxTokens = null,
        int $timeout = 240,
        ?string $reasoningEffort = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        ?RetryStrategy $retry = null,
        ?ConversionLimits $conversionLimits = null,
    ) {
        parent::__construct(
            apiKey: $apiKey,
            model: $model,
            baseUrl: $baseUrl,
            maxTokens: $maxTokens,
            timeout: $timeout,
            reasoningEffort: $reasoningEffort,
            retry: $retry,
            conversionLimits: $conversionLimits,
        );
    }

    public function provider(): string
    {
        return 'meta';
    }

    protected function label(): string
    {
        return 'Meta Model API';
    }

    protected function authHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->apiKey];
    }

    protected function supportsForcedToolChoice(): bool
    {
        return false;
    }

    protected function supportsToolChoiceNone(): bool
    {
        return false;
    }

    protected function retriesGatewayTimeout(): bool
    {
        return false;
    }

    protected static function maxImagesPerRequest(): ?int
    {
        return 50;
    }

    /**
     * Meta caps inline media at 50 MB without saying whether that counts the
     * decoded bytes or the base64 text in the request, so the ceiling assumes the
     * stricter reading: 50 MB of base64 is 37.5 MB decoded.
     */
    public static function maxInlineFileBytes(string $mimeType): int
    {
        return intdiv(self::INLINE_MEDIA_BYTES * 3, 4);
    }

    /** 1 GiB per file (https://dev.meta.ai/docs/file-handling). */
    public static function maxUploadedFileBytes(): ?int
    {
        return 1_073_741_824;
    }

    /** 50 images, counted per request (which bounds any one message too); documents uncapped. */
    public static function maxInlineBlocksPerMessage(string $mimeType): ?int
    {
        return self::isSupportedImageMimeType($mimeType) ? 50 : null;
    }

    /** Meta documents no ceiling for a synchronous request body. */
    public static function maxRequestBytes(): ?int
    {
        return null;
    }

    public static function supportsFileApi(): bool
    {
        return true;
    }
}
