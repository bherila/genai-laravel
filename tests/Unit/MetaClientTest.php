<?php

namespace Bherila\GenAiLaravel\Tests\Unit;

use Bherila\GenAiLaravel\Clients\GenAiClientFactory;
use Bherila\GenAiLaravel\Clients\MetaClient;
use Bherila\GenAiLaravel\ContentBlock;
use Bherila\GenAiLaravel\Credentials\MetaCredentials;
use Bherila\GenAiLaravel\Exceptions\GenAiAuthenticationException;
use Bherila\GenAiLaravel\Exceptions\GenAiException;
use Bherila\GenAiLaravel\Exceptions\GenAiFatalException;
use Bherila\GenAiLaravel\Exceptions\GenAiFileTooLargeException;
use Bherila\GenAiLaravel\Exceptions\GenAiModelUnavailableException;
use Bherila\GenAiLaravel\Exceptions\GenAiUploadException;
use Bherila\GenAiLaravel\GenAiRequest;
use Bherila\GenAiLaravel\Http\RetryStrategy;
use Bherila\GenAiLaravel\PricingBook;
use Bherila\GenAiLaravel\Schema;
use Bherila\GenAiLaravel\ToolChoice;
use Bherila\GenAiLaravel\ToolConfig;
use Bherila\GenAiLaravel\ToolDefinition;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;

/**
 * MetaClient over the shared Chat Completions client. Wire shapes follow Meta's
 * docs (https://dev.meta.ai/docs/protocols/chat-completions, /docs/tool-calling,
 * /docs/file-handling, /docs/error-handling).
 */
class MetaClientTest extends TestCase
{
    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A client built before its fake is registered would reach the real API.
        Http::preventStrayRequests();
    }

    private function client(?int $maxTokens = null, ?string $reasoningEffort = null, int $maxAttempts = 3): MetaClient
    {
        return new MetaClient(
            apiKey: 'test-key',
            maxTokens: $maxTokens,
            reasoningEffort: $reasoningEffort,
            retry: new RetryStrategy(maxAttempts: $maxAttempts, backoffBaseMs: 1, sleeper: function (int $ms): void {
                $this->sleeps[] = $ms;
            }),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $usage
     * @return array<string, mixed>
     */
    private static function completion(array $message, string $finish = 'stop', array $usage = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]): array
    {
        return [
            'id' => 'chatcmpl-1',
            'object' => 'chat.completion',
            'model' => 'muse-spark-1.3',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant'] + $message, 'finish_reason' => $finish]],
            'usage' => $usage,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolCallCompletion(string $id = 'call_1', string $arguments = '{"city":"Boston"}'): array
    {
        return self::completion([
            'content' => null,
            'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => $arguments]]],
        ], 'tool_calls');
    }

    private static function weatherTools(ToolChoice $choice): ToolConfig
    {
        return new ToolConfig(
            [new ToolDefinition('get_weather', 'Current weather', Schema::object(['city' => Schema::string()], ['city']))],
            $choice,
        );
    }

    // ── basics ───────────────────────────────────────────────────────────────

    public function test_provider_and_model(): void
    {
        $client = $this->client();

        $this->assertSame('meta', $client->provider());
        $this->assertSame('muse-spark-1.3', $client->model());
        $this->assertTrue(MetaClient::supportsFileApi());
        $this->assertSame(1_073_741_824, MetaClient::maxUploadedFileBytes());
        $this->assertSame(37_500_000, MetaClient::maxInlineFileBytes('application/pdf'));
        $this->assertSame(50, MetaClient::maxInlineBlocksPerMessage('image/png'));
        $this->assertNull(MetaClient::maxInlineBlocksPerMessage('application/pdf'));
        $this->assertNull(MetaClient::maxRequestBytes());
    }

    public function test_a_plain_turn_is_a_bearer_authenticated_chat_completion_with_the_system_prompt_first(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'Hello!']))]);

        $client = $this->client();
        $response = $client->converse('Be brief.', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);

        $this->assertSame('Hello!', $client->extractText($response));
        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $request->url() === 'https://api.meta.ai/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && $data['model'] === 'muse-spark-1.3'
                && $data['messages'] === [
                    ['role' => 'system', 'content' => 'Be brief.'],
                    ['role' => 'user', 'content' => 'Hi'],
                ]
                && ! array_key_exists('max_completion_tokens', $data)
                && ! array_key_exists('reasoning_effort', $data)
                && ! array_key_exists('tools', $data);
        });
    }

    public function test_max_tokens_and_reasoning_effort_are_sent_when_configured(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);

        $this->client(maxTokens: 4096, reasoningEffort: 'low')
            ->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);

        Http::assertSent(fn (Request $request) => $request->data()['max_completion_tokens'] === 4096
            && $request->data()['reasoning_effort'] === 'low'
            // max_tokens is deprecated in favour of max_completion_tokens.
            && ! array_key_exists('max_tokens', $request->data())
            && $request->data()['messages'][0]['role'] === 'user');
    }

    public function test_usage_takes_cached_tokens_out_of_the_input_bucket(): void
    {
        $usage = $this->client()->extractUsage(self::completion(['content' => 'x'], usage: [
            'prompt_tokens' => 1000,
            'completion_tokens' => 300,
            'total_tokens' => 1300,
            'prompt_tokens_details' => ['cached_tokens' => 800],
            'completion_tokens_details' => ['reasoning_tokens' => 200],
        ]));

        $this->assertSame(200, $usage->inputTokens);
        $this->assertSame(800, $usage->cacheReadInputTokens);
        $this->assertSame(0, $usage->cacheCreationInputTokens);
        // Reasoning is billed as output and is already inside completion_tokens.
        $this->assertSame(300, $usage->outputTokens);
        $this->assertSame(1300, $usage->totalTokens);

        $this->assertSame(0, $this->client()->extractUsage([])->totalTokens);
    }

    public function test_ember_long_prompt_pricing_applies_to_the_whole_request(): void
    {
        $book = PricingBook::fromArray(['meta' => ['muse-ember-1.0' => [
            'input' => 0.10, 'output' => 0.50, 'cache_read' => 0.004,
            'long_prompt' => ['above_tokens' => 200_000, 'input' => 0.30, 'output' => 1.50, 'cache_read' => 0.012],
        ]]]);
        $usage = $this->client()->extractUsage(self::completion(['content' => 'x'], usage: [
            'prompt_tokens' => 300_000, 'completion_tokens' => 1_000_000, 'total_tokens' => 1_300_000,
            'prompt_tokens_details' => ['cached_tokens' => 100_000],
        ]));

        // 200K uncached × $0.30 + 100K cached × $0.012 + 1M output × $1.50.
        $this->assertEqualsWithDelta(0.06 + 0.0012 + 1.50, $book->estimateCost($usage, 'meta', 'muse-ember-1.0'), 1e-9);
    }

    // ── tools ────────────────────────────────────────────────────────────────

    public function test_tools_are_function_definitions_and_calls_come_back_with_their_ids(): void
    {
        Http::fake(['*' => Http::response(self::toolCallCompletion())]);

        $client = $this->client();
        $response = $client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Weather?')]]], self::weatherTools(ToolChoice::auto()));

        $this->assertSame([['id' => 'call_1', 'name' => 'get_weather', 'input' => ['city' => 'Boston']]], $client->extractToolCalls($response));
        $this->assertSame('', $client->extractText($response));
        Http::assertSent(function (Request $request) {
            $tool = $request->data()['tools'][0];

            return $request->data()['tool_choice'] === 'auto'
                && $tool['type'] === 'function'
                && $tool['function']['name'] === 'get_weather'
                && $tool['function']['parameters']['required'] === ['city'];
        });
    }

    public function test_malformed_arguments_decode_to_an_empty_input(): void
    {
        $calls = $this->client()->extractToolCalls(self::toolCallCompletion(arguments: '{not json'));

        $this->assertSame([], $calls[0]['input']);
    }

    /**
     * The format needs the full assistant message (tool_calls included) and then
     * one `tool` message per call, each naming its call's id, ahead of any text.
     */
    public function test_a_tool_loop_replays_the_assistant_turn_then_one_tool_message_per_call(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'Done.']))]);

        $client = $this->client();
        $first = self::completion([
            'content' => 'Checking both.',
            'tool_calls' => [
                ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Boston"}']],
                ['id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{}']],
            ],
        ], 'tool_calls');

        $calls = $client->extractToolCalls($first);
        $client->converse('', [
            ['role' => 'user', 'content' => [ContentBlock::text('Weather?')]],
            $client->extractAssistantMessage($first),
            ['role' => 'user', 'content' => [
                ContentBlock::toolResultFor($calls[0], ['temp_c' => 12]),
                ContentBlock::toolResultFor($calls[1], 'upstream timed out', isError: true),
                ContentBlock::text('Answer in Celsius.'),
            ]],
        ], self::weatherTools(ToolChoice::auto()));

        Http::assertSent(function (Request $request) {
            $messages = $request->data()['messages'];

            return $messages[1] === [
                'role' => 'assistant',
                'content' => 'Checking both.',
                'tool_calls' => [
                    ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Boston"}']],
                    // An empty input is a JSON object, never [].
                    ['id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'get_weather', 'arguments' => '{}']],
                ],
            ]
                && $messages[2] === ['role' => 'tool', 'tool_call_id' => 'call_a', 'content' => '{"temp_c":12}']
                && $messages[3] === ['role' => 'tool', 'tool_call_id' => 'call_b', 'content' => '{"error":"upstream timed out"}']
                && $messages[4] === ['role' => 'user', 'content' => 'Answer in Celsius.']
                && count($messages) === 5;
        });
    }

    public function test_an_assistant_turn_of_only_tool_calls_has_null_content(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);
        $client = $this->client();

        $client->converse('', [
            ['role' => 'user', 'content' => [ContentBlock::text('Weather?')]],
            $client->extractAssistantMessage(self::toolCallCompletion()),
            ['role' => 'user', 'content' => [ContentBlock::toolResult('call_1', ['temp_c' => 12], toolName: 'get_weather')]],
        ]);

        Http::assertSent(fn (Request $request) => array_key_exists('content', $request->data()['messages'][1])
            && $request->data()['messages'][1]['content'] === null);
    }

    /** Meta answers `required` and a named function with a 400, so neither is ever sent. */
    public function test_a_forced_tool_is_named_in_the_system_prompt_and_sent_as_auto(): void
    {
        Http::fake(['*' => Http::response(self::toolCallCompletion())]);

        $client = $this->client();
        $response = $client->converse('Be precise.', [['role' => 'user', 'content' => [ContentBlock::text('Weather?')]]], self::weatherTools(ToolChoice::tool('get_weather')));

        $this->assertCount(1, $client->extractToolCalls($response));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()['tool_choice'] === 'auto'
            && str_starts_with($request->data()['messages'][0]['content'], "Be precise.\n\n")
            && str_contains($request->data()['messages'][0]['content'], '`get_weather`'));
    }

    public function test_a_text_answer_to_a_forced_choice_is_asked_once_more_and_both_turns_are_billed(): void
    {
        Http::fakeSequence()
            ->push(self::completion(['content' => 'It is probably mild.'], usage: [
                'prompt_tokens' => 100, 'completion_tokens' => 10, 'total_tokens' => 110,
                'prompt_tokens_details' => ['cached_tokens' => 40],
            ]))
            ->push(self::toolCallCompletion());

        $client = $this->client();
        $response = $client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Weather?')]]], self::weatherTools(ToolChoice::any()));

        $this->assertCount(1, $client->extractToolCalls($response));
        $usage = $client->extractUsage($response);
        $this->assertSame(110 - 40, $usage->inputTokens);
        $this->assertSame(40, $usage->cacheReadInputTokens);
        $this->assertSame(15, $usage->outputTokens);
        $this->assertSame(125, $usage->totalTokens);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $second = $recorded[1][0]->data()['messages'];
        $this->assertSame('system', $second[0]['role']);
        $this->assertSame(['role' => 'assistant', 'content' => 'It is probably mild.'], $second[2]);
        $this->assertSame('user', $second[3]['role']);
        $this->assertStringContainsString('Call one of the provided tools', $second[3]['content']);
        $this->assertSame('auto', $recorded[1][0]->data()['tool_choice']);
    }

    public function test_tool_choice_none_leaves_the_tools_out(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);

        $this->client()->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]], self::weatherTools(ToolChoice::none()));

        Http::assertSent(fn (Request $request) => ! array_key_exists('tools', $request->data())
            && ! array_key_exists('tool_choice', $request->data()));
    }

    public function test_the_documented_loop_reaches_a_final_answer_through_generate(): void
    {
        Http::fakeSequence()
            ->push(self::toolCallCompletion())
            ->push(self::completion(['content' => 'It is 12°C in Boston.']));

        $client = $this->client();
        $messages = [['role' => 'user', 'content' => [ContentBlock::text('Weather in Boston?')]]];
        $response = GenAiRequest::with($client)->messages($messages)->tools(self::weatherTools(ToolChoice::any()))->generate();

        $messages[] = $response->assistantMessage();
        $messages[] = ['role' => 'user', 'content' => [ContentBlock::toolResultFor($response->toolCalls[0], ['temp_c' => 12])]];
        $final = GenAiRequest::with($client)->messages($messages)->tools(self::weatherTools(ToolChoice::auto()))->generate();

        $this->assertFalse($final->hasToolCalls());
        $this->assertSame('It is 12°C in Boston.', $final->text);
    }

    // ── files ────────────────────────────────────────────────────────────────

    public function test_inline_files_map_to_image_file_and_text_parts(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);

        $this->client()->converse('', [['role' => 'user', 'content' => [
            ContentBlock::document(base64_encode('PNGBYTES'), 'image/png'),
            ContentBlock::document(base64_encode('%PDF-1.4'), 'application/pdf', 'q3.pdf'),
            ContentBlock::document(base64_encode('plain words'), 'text/plain'),
            ContentBlock::text('Summarise.'),
        ]]]);

        Http::assertSent(fn (Request $request) => $request->data()['messages'][0]['content'] === [
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.base64_encode('PNGBYTES')]],
            ['type' => 'file', 'file' => ['filename' => 'q3.pdf', 'file_data' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.4')]],
            ['type' => 'text', 'text' => 'plain words'],
            ['type' => 'text', 'text' => 'Summarise.'],
        ]);
    }

    public function test_an_unsupported_document_type_is_refused_before_sending(): void
    {
        Http::fake();

        try {
            $this->client()->converseWithInlineFile(base64_encode('x'), 'application/zip', 'Read it.');
            $this->fail('Expected GenAiFatalException.');
        } catch (GenAiFatalException $e) {
            $this->assertStringContainsString('application/zip', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_more_than_fifty_images_in_a_request_are_refused_before_sending(): void
    {
        Http::fake();
        $image = ContentBlock::document(base64_encode('PNG'), 'image/png');

        $this->expectException(GenAiFatalException::class);
        $this->expectExceptionMessage('at most 50 images per request; this one has 51');

        try {
            $this->client()->converse('', [
                ['role' => 'user', 'content' => array_fill(0, 30, $image)],
                ['role' => 'assistant', 'content' => [ContentBlock::text('Seen.')]],
                ['role' => 'user', 'content' => array_fill(0, 21, $image)],
            ]);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_an_inline_file_over_the_limit_is_refused(): void
    {
        Http::fake();
        // The base class reads the limit through static::, so a preset's own
        // ceiling is the one enforced. A small one keeps the test small.
        $client = new class(apiKey: 'k') extends MetaClient
        {
            public static function maxInlineFileBytes(string $mimeType): int
            {
                return 4;
            }
        };

        try {
            $client->converseWithInlineFile(base64_encode('%PDF-'), 'application/pdf', 'Read it.');
            $this->fail('Expected GenAiFileTooLargeException.');
        } catch (GenAiFileTooLargeException $e) {
            $this->assertSame(4, $e->limitBytes);
        }

        Http::assertNothingSent();
    }

    public function test_an_upload_over_the_files_api_limit_is_refused_before_sending(): void
    {
        Http::fake();

        // A sparse file: fstat reports 1 GiB + 1 without writing it.
        $path = (string) tempnam(sys_get_temp_dir(), 'genai_meta_oversize_');
        $stream = fopen($path, 'r+');
        ftruncate($stream, (int) MetaClient::maxUploadedFileBytes() + 1);

        try {
            $this->client()->uploadFile($stream, 'application/pdf');
            $this->fail('Expected GenAiFileTooLargeException.');
        } catch (GenAiFileTooLargeException $e) {
            $this->assertSame(1_073_741_824, $e->limitBytes);
        } finally {
            fclose($stream);
            @unlink($path);
        }

        Http::assertNothingSent();
    }

    public function test_upload_is_multipart_with_purpose_and_returns_the_id(): void
    {
        Http::fake(['https://api.meta.ai/v1/files' => Http::response([
            'id' => 'file-842549258569145', 'object' => 'file', 'bytes' => 8, 'purpose' => 'user_data', 'status' => 'uploaded',
        ])]);

        $id = $this->client()->uploadFile('%PDF-1.4', 'application/pdf', 'q3.pdf');

        $this->assertSame('file-842549258569145', $id);
        Http::assertSent(function (Request $request) {
            $fields = collect($request->data())->keyBy('name');

            return $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && str_starts_with($request->header('Content-Type')[0] ?? '', 'multipart/form-data')
                && ($fields['purpose']['contents'] ?? null) === 'user_data'
                && ($fields['file']['filename'] ?? null) === 'q3.pdf';
        });
    }

    public function test_upload_failure_is_an_upload_exception(): void
    {
        Http::fake(['*' => Http::response('storage full', 400)]);

        $this->expectException(GenAiUploadException::class);

        $this->client()->uploadFile('%PDF-1.4', 'application/pdf', 'q3.pdf');
    }

    public function test_a_file_reference_is_a_file_part_with_its_id(): void
    {
        Http::fake(['*' => Http::response(self::completion(['content' => '42']))]);

        $this->client()->converseWithFileRef('file-1', 'application/pdf', 'Revenue?');

        Http::assertSent(fn (Request $request) => $request->data()['messages'][0]['content'] === [
            ['type' => 'file', 'file' => ['file_id' => 'file-1']],
            ['type' => 'text', 'text' => 'Revenue?'],
        ]);
    }

    public function test_an_uploaded_image_cannot_be_referenced(): void
    {
        Http::fake();

        $this->expectException(GenAiFatalException::class);

        $this->client()->converseWithFileRef('file-1', 'image/png', 'Describe it.');
    }

    public function test_deleting_a_file_already_gone_is_quiet_and_other_failures_are_logged(): void
    {
        Http::fake([
            'https://api.meta.ai/v1/files/file-gone' => Http::response('', 404),
            'https://api.meta.ai/v1/files/file-busy' => Http::response('oops', 500),
        ]);
        Log::spy();

        $client = $this->client();
        $client->deleteFile('file-gone');
        Log::shouldNotHaveReceived('warning');

        $client->deleteFile('file-busy');
        Log::shouldHaveReceived('warning')->once();
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === 'https://api.meta.ai/v1/files/file-gone');
    }

    // ── models, credentials, errors ──────────────────────────────────────────

    public function test_list_models_normalises_the_model_list(): void
    {
        Http::fake(['https://api.meta.ai/v1/models' => Http::response(['object' => 'list', 'data' => [
            ['id' => 'muse-spark-1.3', 'object' => 'model', 'created' => 1_790_000_000, 'owned_by' => 'meta'],
            ['id' => 'muse-ember-1.0', 'object' => 'model', 'created' => 1_780_000_000, 'owned_by' => 'meta'],
        ]])]);

        $models = $this->client()->listModels();

        $this->assertSame(['muse-spark-1.3', 'muse-ember-1.0'], array_map(fn ($m) => $m->id, $models));
        $this->assertSame('meta', $models[0]->provider);
        $this->assertSame('meta', $models[0]->raw['owned_by']);
    }

    public function test_check_credentials(): void
    {
        Http::fakeSequence()
            ->push(['object' => 'list', 'data' => []])
            ->push(['error' => ['message' => 'Unauthorized', 'type' => 'authentication_error', 'param' => null, 'code' => 'invalid_api_key']], 401)
            ->push(['error' => ['message' => 'Forbidden']], 403)
            ->push('down', 500);

        $client = $this->client();
        $this->assertTrue($client->checkCredentials());
        $this->assertFalse($client->checkCredentials());
        $this->assertFalse($client->checkCredentials());

        $this->expectException(GenAiFatalException::class);
        $client->checkCredentials();
    }

    public function test_an_unknown_model_is_a_model_unavailable_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => [
            'message' => 'The model `bogus-model` does not exist or is not available',
            'type' => 'invalid_request_error', 'param' => null, 'code' => 'model_not_found',
        ]], 404)]);

        try {
            $this->client()->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);
            $this->fail('Expected GenAiModelUnavailableException.');
        } catch (GenAiModelUnavailableException $e) {
            $this->assertSame('meta', $e->provider);
            $this->assertSame('muse-spark-1.3', $e->modelId);
        }
    }

    public function test_a_rejected_key_is_an_authentication_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => [
            'message' => 'Unauthorized', 'type' => 'authentication_error', 'param' => null, 'code' => 'invalid_api_key',
        ]], 401)]);

        $this->expectException(GenAiAuthenticationException::class);

        $this->client()->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);
    }

    public function test_a_payload_error_stays_a_plain_fatal(): void
    {
        Http::fake(['*' => Http::response(['error' => [
            'message' => 'stop is not supported', 'type' => 'invalid_request_error', 'param' => 'stop', 'code' => null,
        ]], 400)]);

        try {
            $this->client()->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);
            $this->fail('Expected GenAiFatalException.');
        } catch (GenAiFatalException $e) {
            $this->assertNotInstanceOf(GenAiAuthenticationException::class, $e);
            $this->assertNotInstanceOf(GenAiModelUnavailableException::class, $e);
        }
    }

    public function test_a_rate_limit_is_retried_after_the_advertised_delay(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['message' => 'slow down', 'type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '2'])
            ->push(self::completion(['content' => 'ok']));

        $client = new MetaClient(apiKey: 'k', retry: new RetryStrategy(maxAttempts: 3, backoffBaseMs: 1, backoffMaxMs: 60_000, sleeper: function (int $ms): void {
            $this->sleeps[] = $ms;
        }));
        $response = $client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);

        $this->assertSame('ok', $client->extractText($response));
        $this->assertSame([2000], $this->sleeps);
    }

    /** Meta: a non-streamed request that timed out at the gateway will time out again. */
    public function test_a_gateway_timeout_is_not_retried(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'timeout', 'type' => 'server_error', 'code' => 'gateway_timeout']], 504)]);

        try {
            $this->client()->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);
            $this->fail('Expected GenAiException.');
        } catch (GenAiException $e) {
            $this->assertStringContainsString('504', $e->getMessage());
        }

        Http::assertSentCount(1);
        $this->assertSame([], $this->sleeps);
    }

    public function test_an_overloaded_service_is_retried(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['message' => 'busy', 'type' => 'server_error', 'code' => 'service_overloaded']], 503)
            ->push(self::completion(['content' => 'ok']));

        $client = $this->client();

        $this->assertSame('ok', $client->extractText($client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]])));
        Http::assertSentCount(2);
    }

    // ── factory ──────────────────────────────────────────────────────────────

    public function test_the_factory_builds_a_meta_client_from_config(): void
    {
        config([
            'genai.providers.meta' => [
                'api_key' => 'cfg-key',
                'model' => 'muse-ember-1.0',
                'base_url' => 'https://meta.example.test/v1/',
                'max_tokens' => '2048',
                'reasoning_effort' => 'medium',
            ],
        ]);
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);

        $client = GenAiClientFactory::make('meta');
        $this->assertInstanceOf(MetaClient::class, $client);
        $this->assertSame('muse-ember-1.0', $client->model());

        $client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://meta.example.test/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer cfg-key')
            && $request->data()['max_completion_tokens'] === 2048
            && $request->data()['reasoning_effort'] === 'medium');
    }

    public function test_meta_credentials_select_the_provider_and_override_the_key_and_model(): void
    {
        config(['genai.providers.meta' => ['api_key' => 'deployment-key']]);
        Http::fake(['*' => Http::response(self::completion(['content' => 'ok']))]);

        $client = GenAiClientFactory::make(credentials: new MetaCredentials(apiKey: 'tenant-key', model: 'muse-spark-1.2'));
        $client->converse('', [['role' => 'user', 'content' => [ContentBlock::text('Hi')]]]);

        $this->assertSame('meta', $client->provider());
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer tenant-key')
            && $request->data()['model'] === 'muse-spark-1.2'
            && ! array_key_exists('max_completion_tokens', $request->data()));
    }

    public function test_empty_meta_credentials_never_borrow_the_deployment_key(): void
    {
        config(['genai.providers.meta' => ['api_key' => 'deployment-key']]);

        $this->expectException(GenAiException::class);
        $this->expectExceptionMessage('genai.providers.meta.api_key');

        GenAiClientFactory::make(credentials: new MetaCredentials(apiKey: ''));
    }

    public function test_the_factory_requires_a_key(): void
    {
        config(['genai.providers.meta' => []]);

        $this->expectException(GenAiException::class);
        $this->expectExceptionMessage('genai.providers.meta.api_key is not set.');

        GenAiClientFactory::make('meta');
    }
}
