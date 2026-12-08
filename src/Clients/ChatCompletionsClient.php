<?php

namespace Bherila\GenAiLaravel\Clients;

use Bherila\GenAiLaravel\ContentBlock;
use Bherila\GenAiLaravel\Contracts\GenAiClient;
use Bherila\GenAiLaravel\Contracts\HeartbeatAwareClient;
use Bherila\GenAiLaravel\Exceptions\GenAiException;
use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\Exceptions\GenAiFileTooLargeException;
use Bherila\GenAiLaravel\Exceptions\GenAiUploadException;
use Bherila\GenAiLaravel\FileConversion\ConversionLimits;
use Bherila\GenAiLaravel\FileConversion\SpreadsheetToText;
use Bherila\GenAiLaravel\FileConversion\WordDocumentToPdf;
use Bherila\GenAiLaravel\FileLimits;
use Bherila\GenAiLaravel\Http\HasTransportHeartbeat;
use Bherila\GenAiLaravel\Http\RetryStrategy;
use Bherila\GenAiLaravel\ModelInfo;
use Bherila\GenAiLaravel\ToolChoice;
use Bherila\GenAiLaravel\ToolConfig;
use Bherila\GenAiLaravel\ToolDefinition;
use Bherila\GenAiLaravel\Usage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * GenAiClient for providers that speak the OpenAI-style Chat Completions wire
 * format: `POST {base}/chat/completions`, `GET {base}/models`, `POST {base}/files`.
 *
 * Many providers serve that format, and they differ in their details: the base
 * URL, how the key is sent, their size limits, and which `tool_choice` values
 * they honour. A subclass supplies those details; everything about the wire
 * format itself lives here. MetaClient is the first such subclass.
 *
 * Mapping to the shared contract:
 *  - The system prompt is the first message, with role `system`.
 *  - A tool result becomes its own `role: tool` message carrying the call's id,
 *    sent ahead of anything else in the same turn, because the format requires
 *    tool messages to follow the assistant message that made the calls.
 *  - Inline images are `image_url` parts with a data URL; PDFs are `file` parts;
 *    plain text is decoded into a text part. Word documents are rendered to PDF
 *    and spreadsheets to text when the optional converters are installed.
 *  - A forced tool choice on a provider that refuses one is served by asking
 *    with `auto` and naming the tool in the system prompt (see
 *    converseWithUnforcedToolChoice()).
 */
abstract class ChatCompletionsClient implements GenAiClient, HeartbeatAwareClient
{
    use HasTransportHeartbeat;

    /** MIME types sent as an `image_url` part. */
    protected const SUPPORTED_IMAGE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    /** MIME types sent as they are: PDFs as a `file` part, plain text as a text part. */
    protected const SUPPORTED_DOCUMENT_MIME_TYPES = [
        'application/pdf',
        'text/plain',
    ];

    protected PendingRequest $http;

    protected RetryStrategy $retry;

    /**
     * Ceilings for the Office-document conversions this client runs on the
     * caller's behalf. Best-effort resource guards, not a sandbox: see
     * ConversionLimits before feeding it documents from untrusted users.
     */
    protected ConversionLimits $conversionLimits;

    protected string $baseUrl;

    /**
     * @param  int|null  $maxTokens  Sent as `max_completion_tokens`; null leaves
     *                               the bound to the provider. Reasoning tokens
     *                               count against it.
     * @param  string|null  $reasoningEffort  Sent as `reasoning_effort` when set.
     */
    public function __construct(
        protected readonly string $apiKey,
        protected readonly string $model,
        string $baseUrl,
        protected readonly ?int $maxTokens = null,
        protected readonly int $timeout = 240,
        protected readonly ?string $reasoningEffort = null,
        ?RetryStrategy $retry = null,
        ?ConversionLimits $conversionLimits = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->conversionLimits = $conversionLimits ?? ConversionLimits::fromConfig();
        $this->http = Http::withHeaders($this->authHeaders() + ['Content-Type' => 'application/json'])
            ->timeout($timeout);
        // Bound to provider + model so a rejected model id or credential comes back
        // as a GenAiConfigurationException instead of an unclassified fatal.
        $this->retry = ($retry ?? RetryStrategy::fromConfig())->forProvider($this->provider(), $this->model);
    }

    // ── What a provider supplies ─────────────────────────────────────────────

    /** Human-readable API name for errors and logs, e.g. "Meta Model API". */
    abstract protected function label(): string;

    /**
     * Headers that authenticate a request.
     *
     * @return array<string, string>
     */
    abstract protected function authHeaders(): array;

    /** Whether `tool_choice` `required` and a named function are honoured. */
    protected function supportsForcedToolChoice(): bool
    {
        return true;
    }

    /**
     * Whether `tool_choice: "none"` is accepted. When it is not, ToolChoice::none()
     * leaves the tools out of the request instead, which has the same effect.
     */
    protected function supportsToolChoiceNone(): bool
    {
        return true;
    }

    /**
     * Whether a 504 is worth sending again unchanged. A provider whose 504 means
     * "this request ran past the gateway's time limit" will time out again, so
     * retrying only multiplies the wait.
     */
    protected function retriesGatewayTimeout(): bool
    {
        return true;
    }

    /** The `purpose` an upload is filed under. */
    protected function filePurpose(): string
    {
        return 'user_data';
    }

    /** At most this many image parts in one request, or null when not documented. */
    protected static function maxImagesPerRequest(): ?int
    {
        return null;
    }

    // ── Contract ─────────────────────────────────────────────────────────────

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @return list<string>
     */
    public static function supportedImageMimeTypes(): array
    {
        return static::SUPPORTED_IMAGE_MIME_TYPES;
    }

    public static function isSupportedImageMimeType(string $mimeType): bool
    {
        return in_array($mimeType, static::SUPPORTED_IMAGE_MIME_TYPES, true);
    }

    /**
     * @return list<string>
     */
    public static function supportedDocumentMimeTypes(): array
    {
        return static::SUPPORTED_DOCUMENT_MIME_TYPES;
    }

    public static function isSupportedDocumentMimeType(string $mimeType): bool
    {
        return in_array($mimeType, static::SUPPORTED_DOCUMENT_MIME_TYPES, true);
    }

    /**
     * Upload a file and return its id.
     *
     * Read the provider's own scoping rules before using this for multi-tenant
     * data: an uploaded file is usually visible to every key of the account or
     * team that uploaded it, not only to the request that uses it.
     *
     * @param  resource|string  $fileContent
     *
     * @throws GenAiFileTooLargeException When the file exceeds maxUploadedFileBytes().
     * @throws GenAiUploadException When the provider rejects or fails the upload.
     */
    public function uploadFile(mixed $fileContent, string $mimeType, string $displayName = ''): string
    {
        $limit = static::maxUploadedFileBytes();
        $size = FileLimits::contentLength($fileContent);
        if ($size !== null && $limit !== null) {
            FileLimits::assertWithin($size, $limit, $this->label().' Files API', 'the uploaded file');
        }

        $filename = $displayName !== '' ? $displayName : 'genai-upload-'.time();

        // Built from scratch rather than from $this->http: that one pins
        // Content-Type: application/json, which would break the multipart body.
        // Laravel writes the form fields before the attached file, the order the
        // providers recommend.
        $response = Http::withHeaders($this->authHeaders())
            ->attach('file', $fileContent, $filename, ['Content-Type' => $mimeType])
            ->timeout($this->timeout)
            ->post($this->baseUrl.'/files', ['purpose' => $this->filePurpose()]);

        if (! $response->successful()) {
            throw new GenAiUploadException(
                $this->label().' file upload failed with HTTP '.$response->status().': '.$response->body(),
                status: $response->status(),
                body: $response->body(),
            );
        }

        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new GenAiUploadException(
                $this->label().' file upload succeeded but returned no file id.',
                status: $response->status(),
                body: $response->body(),
            );
        }

        return $id;
    }

    /**
     * Delete an uploaded file.
     *
     * A 404 means the file is already gone, which is what the caller wanted.
     * Other failures are logged rather than thrown: deletion is cleanup, usually
     * run from a `finally` block, and throwing there would mask the original error.
     */
    public function deleteFile(string $fileRef): void
    {
        try {
            $response = $this->http->delete($this->baseUrl.'/files/'.rawurlencode($fileRef));
            if (! $response->successful() && $response->status() !== 404) {
                Log::warning($this->label().': failed to delete file', [
                    'file_ref' => $fileRef,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning($this->label().': failed to delete file', ['file_ref' => $fileRef, 'error' => $e->getMessage()]);
        }
    }

    public function converseWithFileRef(string $fileRef, string $mimeType, string $prompt, ?ToolConfig $toolConfig = null): array
    {
        return $this->converse('', [[
            'role' => 'user',
            'content' => [ContentBlock::fileReference($fileRef, $mimeType), ContentBlock::text($prompt)],
        ]], $toolConfig);
    }

    public function converseWithInlineFile(string $fileBytes, string $mimeType, string $prompt, string $system = '', ?ToolConfig $toolConfig = null): array
    {
        return $this->converse($system, [[
            'role' => 'user',
            'content' => [ContentBlock::document($fileBytes, $mimeType), ContentBlock::text($prompt)],
        ]], $toolConfig);
    }

    /**
     * @param  list<array{role: string, content: list<ContentBlock>}>  $messages
     */
    public function converse(string $system, array $messages, ?ToolConfig $toolConfig = null): array
    {
        $nativeMessages = $this->convertMessages($messages, $this->spreadsheetLimitsFor($system, $messages, $toolConfig));

        if ($toolConfig !== null && self::isForced($toolConfig->choice) && ! $this->supportsForcedToolChoice()) {
            return $this->converseWithUnforcedToolChoice($system, $nativeMessages, $toolConfig);
        }

        return $this->sendChat($this->buildPayload($system, $nativeMessages, $toolConfig, false));
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function extractText(array $response): string
    {
        $content = self::responseMessage($response)['content'] ?? null;

        if (is_string($content)) {
            return $content;
        }

        $text = '';
        foreach (is_array($content) ? $content : [] as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array{id: string, name: string, input: array<string, mixed>}>
     */
    public function extractToolCalls(array $response): array
    {
        $calls = [];
        foreach (self::responseToolCalls($response) as $call) {
            $calls[] = [
                // Required back as `tool_call_id` on the matching tool message.
                'id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($call['function']['name'] ?? ''),
                'input' => self::decodeArguments($call['function']['arguments'] ?? null),
            ];
        }

        return $calls;
    }

    /**
     * Rebuilds the assistant turn from its text and its tool calls, ids included.
     *
     * Chat Completions carries nothing else from one turn to the next (reasoning,
     * where a provider returns any, is not replayed by this format), so nothing
     * else is kept: replaying a response-only field such as `refusal` or
     * `annotations` is what some providers reject.
     *
     * @param  array<string, mixed>  $response
     * @return array{role: string, content: list<ContentBlock>}
     */
    public function extractAssistantMessage(array $response): array
    {
        $content = [];

        $text = $this->extractText($response);
        if ($text !== '') {
            $content[] = ContentBlock::text($text);
        }

        foreach ($this->extractToolCalls($response) as $call) {
            $content[] = ContentBlock::toolCall($call['id'], $call['name'], $call['input']);
        }

        return ['role' => 'assistant', 'content' => $content];
    }

    public function checkCredentials(): bool
    {
        $response = $this->http->get($this->baseUrl.'/models');
        if ($response->successful()) {
            return true;
        }
        if (in_array($response->status(), [401, 403], true)) {
            return false;
        }
        throw new GenAiFatalException('checkCredentials error '.$response->status().': '.$response->body());
    }

    /**
     * The format's model list is one unpaginated `{"object": "list", "data": [...]}`.
     * No pricing comes back; see PricingBook.
     *
     * @return list<ModelInfo>
     */
    public function listModels(): array
    {
        $payload = $this->retry->execute(
            fn () => $this->http->get($this->baseUrl.'/models'),
            $this->label().' list models',
        )->json() ?? [];

        $models = [];
        foreach ($payload['data'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id = (string) ($entry['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $models[] = new ModelInfo(id: $id, name: $id, provider: $this->provider(), raw: $entry);
        }

        return $models;
    }

    /**
     * `prompt_tokens` includes the cached ones (`prompt_tokens_details.cached_tokens`),
     * so the cached count is taken out of the input bucket to keep the three input
     * buckets non-overlapping. Reasoning tokens are part of `completion_tokens`
     * and billed as output, so they stay there.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractUsage(array $response): Usage
    {
        $u = $response['usage'] ?? null;
        if (! is_array($u)) {
            return Usage::empty();
        }

        $prompt = (int) ($u['prompt_tokens'] ?? 0);
        $output = (int) ($u['completion_tokens'] ?? 0);
        $cached = min($prompt, (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0));

        return new Usage(
            inputTokens: $prompt - $cached,
            outputTokens: $output,
            totalTokens: (int) ($u['total_tokens'] ?? ($prompt + $output)),
            cacheReadInputTokens: $cached,
            cacheCreationInputTokens: 0,
            raw: $u,
        );
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    /**
     * Serve a forced tool choice on a provider that refuses one.
     *
     * The request goes out with `tool_choice: auto` and a system instruction
     * naming the tool (or "one of the tools") the caller asked to force. A model
     * that still ends its turn in plain text is asked once more, in the same
     * conversation, to answer through the tool; the returned response is that
     * second turn, with both turns' token usage summed into `usage` so cost
     * accounting sees every token billed. A reply that still carries no tool call
     * is returned as it is: the caller's missing-tool-call handling applies, as it
     * would to any malformed answer.
     *
     * @param  list<array<string, mixed>>  $nativeMessages
     * @return array<string, mixed>
     */
    private function converseWithUnforcedToolChoice(string $system, array $nativeMessages, ToolConfig $toolConfig): array
    {
        $choice = $toolConfig->choice;
        $instruction = $choice->type === ToolChoice::TOOL
            ? sprintf('Answer by calling the `%s` tool. Do not answer in plain text.', $choice->toolName)
            : 'Answer by calling one of the provided tools. Do not answer in plain text.';
        $steeredSystem = $system === '' ? $instruction : $system."\n\n".$instruction;

        $payload = $this->buildPayload($steeredSystem, $nativeMessages, $toolConfig, true);
        $first = $this->sendChat($payload);

        $text = $this->extractText($first);
        $finish = $first['choices'][0]['finish_reason'] ?? null;
        if ($this->extractToolCalls($first) !== [] || $finish !== 'stop' || $text === '') {
            return $first;
        }

        $reminder = $choice->type === ToolChoice::TOOL
            ? sprintf('Call the `%s` tool now with your answer.', $choice->toolName)
            : 'Call one of the provided tools now with your answer.';
        $payload['messages'][] = ['role' => 'assistant', 'content' => $text];
        $payload['messages'][] = ['role' => 'user', 'content' => $reminder];

        $second = $this->sendChat($payload);
        $second['usage'] = self::sumUsage(
            is_array($first['usage'] ?? null) ? $first['usage'] : [],
            is_array($second['usage'] ?? null) ? $second['usage'] : [],
        );

        return $second;
    }

    /**
     * @param  list<array<string, mixed>>  $nativeMessages
     * @return array<string, mixed>
     */
    private function buildPayload(string $system, array $nativeMessages, ?ToolConfig $toolConfig, bool $unforceToolChoice): array
    {
        $messages = $system === ''
            ? $nativeMessages
            : [['role' => 'system', 'content' => $system], ...$nativeMessages];

        $payload = ['model' => $this->model, 'messages' => $messages];

        if ($this->maxTokens !== null) {
            $payload['max_completion_tokens'] = $this->maxTokens;
        }
        if ($this->reasoningEffort !== null && $this->reasoningEffort !== '') {
            $payload['reasoning_effort'] = $this->reasoningEffort;
        }

        if ($toolConfig !== null && $toolConfig->tools !== []) {
            if ($toolConfig->choice->type === ToolChoice::NONE && ! $this->supportsToolChoiceNone()) {
                return $payload;
            }

            $payload['tools'] = $this->toolsToNative($toolConfig);
            $payload['tool_choice'] = $unforceToolChoice ? 'auto' : self::toolChoiceToNative($toolConfig->choice);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sendChat(array $payload): array
    {
        FileLimits::assertRequestWithin($payload, static::maxRequestBytes(), $this->label());

        $response = $this->retry->execute(
            fn () => $this->heartbeatSend(fn () => $this->refuseUnretryableTimeout(
                $this->heartbeatHttp($this->http)->post($this->baseUrl.'/chat/completions', $payload),
            )),
            $this->label().' chat completions',
            $this->transportHeartbeat,
        );

        return $response->json() ?? [];
    }

    /**
     * Stop the shared retry policy from resending a request the provider has
     * already said took too long.
     */
    private function refuseUnretryableTimeout(Response $response): Response
    {
        if ($response->status() === 504 && ! $this->retriesGatewayTimeout()) {
            Log::error($this->label().' chat completions request timed out at the gateway', [
                'status' => 504,
                'body' => $response->body(),
            ]);

            throw new GenAiException(
                $this->label().' chat completions error 504 (gateway timeout, not retried: sending the same '
                .'request again would time out again; shorten it or raise the provider-side limit): '.$response->body()
            );
        }

        return $response;
    }

    private static function isForced(ToolChoice $choice): bool
    {
        return $choice->type === ToolChoice::ANY || $choice->type === ToolChoice::TOOL;
    }

    /**
     * @return string|array<string, mixed>
     */
    private static function toolChoiceToNative(ToolChoice $choice): string|array
    {
        return match ($choice->type) {
            ToolChoice::ANY => 'required',
            ToolChoice::NONE => 'none',
            ToolChoice::TOOL => ['type' => 'function', 'function' => ['name' => (string) $choice->toolName]],
            default => 'auto',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolsToNative(ToolConfig $config): array
    {
        return array_map(fn (ToolDefinition $t) => [
            'type' => 'function',
            'function' => [
                'name' => $t->name,
                'description' => $t->description,
                'parameters' => $t->inputSchema->jsonSerialize(),
            ],
        ], $config->tools);
    }

    /**
     * Add two `usage` objects field by field, nested detail objects included;
     * non-numeric fields come from the later one.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @return array<string, mixed>
     */
    private static function sumUsage(array $first, array $second): array
    {
        $sum = $second;
        foreach ($first as $key => $value) {
            $other = $second[$key] ?? null;
            if (is_int($value) && (is_int($other) || ! array_key_exists($key, $second))) {
                $sum[$key] = $value + (int) $other;
            } elseif (is_array($value) && (is_array($other) || ! array_key_exists($key, $second))) {
                $sum[$key] = self::sumUsage($value, is_array($other) ? $other : []);
            }
        }

        return $sum;
    }

    // ── Response helpers ─────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private static function responseMessage(array $response): array
    {
        $message = $response['choices'][0]['message'] ?? null;

        return is_array($message) ? $message : [];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    private static function responseToolCalls(array $response): array
    {
        $calls = self::responseMessage($response)['tool_calls'] ?? null;
        if (! is_array($calls)) {
            return [];
        }

        return array_values(array_filter($calls, static fn ($call) => is_array($call)));
    }

    /**
     * `function.arguments` is a JSON string on the wire. Some servers send the
     * object itself; anything that does not decode to an object becomes [].
     *
     * @return array<string, mixed>
     */
    private static function decodeArguments(mixed $arguments): array
    {
        if (is_array($arguments)) {
            return $arguments;
        }
        if (! is_string($arguments) || $arguments === '') {
            return [];
        }

        $decoded = json_decode($arguments, true);

        return is_array($decoded) ? $decoded : [];
    }

    // ── Message conversion ───────────────────────────────────────────────────

    /**
     * @param  list<array{role: string, content: list<ContentBlock>}>  $messages
     * @return list<array<string, mixed>>
     */
    private function convertMessages(array $messages, ConversionLimits $spreadsheetLimits): array
    {
        $native = [];
        $images = 0;

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant') {
                $native[] = $this->assistantToNative($message['content']);

                continue;
            }

            // Tool results first: the format needs each `tool` message straight
            // after the assistant message whose call it answers.
            $parts = [];
            foreach ($message['content'] as $block) {
                if ($block->type === ContentBlock::TYPE_TOOL_RESULT) {
                    $native[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) $block->toolCallId,
                        // No error flag exists in this format, so an error is
                        // spelled out as {"error": …}, as Gemini receives it.
                        'content' => $block->isError
                            ? (json_encode($block->toolResultAsArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '')
                            : $block->toolResultAsText(),
                    ];

                    continue;
                }

                $part = $this->contentBlockToPart($block, $spreadsheetLimits);
                if (($part['type'] ?? '') === 'image_url') {
                    $images++;
                }
                $parts[] = $part;
            }

            if ($parts === []) {
                continue;
            }

            $native[] = [
                'role' => $message['role'],
                'content' => count($parts) === 1 && ($parts[0]['type'] ?? '') === 'text' && array_keys($parts[0]) === ['type', 'text']
                    ? $parts[0]['text']
                    : $parts,
            ];
        }

        $limit = static::maxImagesPerRequest();
        if ($limit !== null && $images > $limit) {
            throw new GenAiFatalException(sprintf(
                '%s accepts at most %d images per request; this one has %d. Split them across requests.',
                $this->label(),
                $limit,
                $images,
            ));
        }

        return $native;
    }

    /**
     * @param  list<ContentBlock>  $blocks
     * @return array<string, mixed>
     */
    private function assistantToNative(array $blocks): array
    {
        $text = '';
        $toolCalls = [];

        foreach ($blocks as $block) {
            if ($block->type === ContentBlock::TYPE_TOOL_CALL) {
                $input = $block->toolInput ?? [];
                $toolCalls[] = [
                    'id' => (string) $block->toolCallId,
                    'type' => 'function',
                    'function' => [
                        'name' => (string) $block->toolName,
                        // An empty input must encode as {} — [] would be a JSON array.
                        'arguments' => json_encode($input === [] ? (object) [] : $input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                    ],
                ];

                continue;
            }

            if ($block->type === ContentBlock::TYPE_TEXT) {
                $text .= (string) $block->text;

                continue;
            }

            throw new GenAiFatalException(sprintf(
                '%s: an assistant message can carry only text and tool calls, not a %s block.',
                $this->label(),
                $block->type,
            ));
        }

        $message = ['role' => 'assistant', 'content' => $text === '' && $toolCalls !== [] ? null : $text];
        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    private function contentBlockToPart(ContentBlock $block, ConversionLimits $spreadsheetLimits): array
    {
        if ($block->type === ContentBlock::TYPE_PROVIDER_RAW) {
            return $block->providerMetadata;
        }

        if ($block->type === ContentBlock::TYPE_TEXT) {
            return ['type' => 'text', 'text' => (string) $block->text];
        }

        if ($block->type === ContentBlock::TYPE_FILE_REFERENCE) {
            if (static::isSupportedImageMimeType((string) $block->mimeType)) {
                throw new GenAiFatalException(sprintf(
                    '%s takes images inline only; an uploaded file id can stand in for a document, not an image. '
                    .'Send the image with ContentBlock::document().',
                    $this->label(),
                ));
            }

            return ['type' => 'file', 'file' => ['file_id' => (string) $block->fileRef]];
        }

        if ($block->type === ContentBlock::TYPE_DOCUMENT) {
            return $this->documentToPart($block, $spreadsheetLimits);
        }

        throw new GenAiFatalException($block->type === ContentBlock::TYPE_TOOL_CALL
            ? $this->label().': a tool call can only be sent in an assistant message.'
            : sprintf('%s cannot send a %s block.', $this->label(), $block->type));
    }

    /**
     * @return array<string, mixed>
     */
    private function documentToPart(ContentBlock $block, ConversionLimits $spreadsheetLimits): array
    {
        $mime = (string) $block->mimeType;
        $base64 = (string) $block->base64;

        if ($mime === 'text/plain') {
            $decoded = base64_decode($base64, true);
            if ($decoded === false) {
                throw new GenAiFatalException(
                    $this->label().' text/plain document: content is not valid base64. '
                    .'ContentBlock::document() expects base64-encoded bytes.'
                );
            }
            $this->assertInlineSizeWithinLimit($base64, $mime);

            return ['type' => 'text', 'text' => $decoded];
        }

        if (static::isSupportedImageMimeType($mime)) {
            $this->assertInlineSizeWithinLimit($base64, $mime);

            return ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.$base64]];
        }

        if ($mime === 'application/pdf') {
            $this->assertInlineSizeWithinLimit($base64, $mime);

            return self::pdfPart($base64, $block->name);
        }

        // Word documents (doc / docx / odt / rtf): render to PDF. Requires
        // phpoffice/phpword plus a PDF renderer (dompdf / mpdf / tcpdf).
        if (WordDocumentToPdf::supports($mime) && WordDocumentToPdf::isAvailable()) {
            $pdf = WordDocumentToPdf::convert($base64, $mime, $this->conversionLimits);
            $this->assertInlineSizeWithinLimit($pdf, 'application/pdf');

            return self::pdfPart($pdf, $block->name === null ? null : pathinfo($block->name, PATHINFO_FILENAME).'.pdf');
        }

        // Spreadsheets (xlsx / xls / ods / csv): inline the extracted cell data as text.
        if (SpreadsheetToText::supports($mime) && SpreadsheetToText::isAvailable()) {
            return ['type' => 'text', 'text' => SpreadsheetToText::convert($base64, $mime, $spreadsheetLimits)];
        }

        throw new GenAiFatalException(sprintf(
            '%s does not accept %s. Documents: %s. Images: %s. '
            .'Install phpoffice/phpword + dompdf/dompdf for automatic doc/docx → PDF, '
            .'or phpoffice/phpspreadsheet for xlsx/xls/ods/csv → text conversion. '
            .'For other formats, extract the content yourself and send it as text.',
            $this->label(),
            $mime === '' ? '(no MIME type)' : $mime,
            implode(', ', static::SUPPORTED_DOCUMENT_MIME_TYPES),
            implode(', ', static::SUPPORTED_IMAGE_MIME_TYPES),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function pdfPart(string $base64, ?string $name): array
    {
        return ['type' => 'file', 'file' => [
            'filename' => $name !== null && $name !== '' ? $name : 'document.pdf',
            'file_data' => 'data:application/pdf;base64,'.$base64,
        ]];
    }

    /**
     * @throws GenAiFileTooLargeException
     */
    private function assertInlineSizeWithinLimit(string $base64, string $mimeType): void
    {
        FileLimits::assertWithin(
            FileLimits::decodedLength($base64),
            static::maxInlineFileBytes($mimeType),
            $this->label(),
            sprintf('inline %s content', $mimeType === '' ? 'file' : $mimeType),
        );
    }

    /**
     * Conversion limits tightened to what this request can still afford to spend
     * on extracted spreadsheet text, when the provider caps the whole request.
     * See AnthropicClient::spreadsheetLimitsFor() for the reasoning.
     *
     * @param  list<array{role: string, content: list<ContentBlock>}>  $messages
     */
    private function spreadsheetLimitsFor(string $system, array $messages, ?ToolConfig $toolConfig): ConversionLimits
    {
        $budget = static::maxRequestBytes();
        if ($budget === null) {
            return $this->conversionLimits;
        }

        $committed = strlen($system);
        if ($toolConfig !== null) {
            $committed += strlen((string) json_encode($this->toolsToNative($toolConfig)));
        }

        $conversions = 0;
        foreach ($messages as $message) {
            foreach ($message['content'] as $block) {
                if ($block->type === ContentBlock::TYPE_DOCUMENT
                    && ! static::isSupportedDocumentMimeType((string) $block->mimeType)
                    && ! static::isSupportedImageMimeType((string) $block->mimeType)
                    && SpreadsheetToText::supports((string) $block->mimeType)
                    && SpreadsheetToText::isAvailable()) {
                    $conversions++;

                    continue;
                }
                $committed += match ($block->type) {
                    ContentBlock::TYPE_DOCUMENT => strlen((string) $block->base64),
                    ContentBlock::TYPE_TEXT => strlen((string) $block->text),
                    default => strlen((string) json_encode([$block->toolInput, $block->toolResult, $block->providerMetadata])),
                };
            }
        }

        if ($conversions === 0) {
            return $this->conversionLimits;
        }

        $allowance = FileLimits::conversionOutputAllowance($budget, $committed, $conversions);

        return $allowance === null ? $this->conversionLimits : $this->conversionLimits->withMaxOutputBytes($allowance);
    }
}
