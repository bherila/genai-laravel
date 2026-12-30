<?php

namespace Bherila\GenAiLaravel\Tests\Live;

use Bherila\GenAiLaravel\Clients\AnthropicClient;
use Bherila\GenAiLaravel\Clients\BedrockClient;
use Bherila\GenAiLaravel\Clients\GeminiClient;
use Bherila\GenAiLaravel\Clients\MetaClient;
use Bherila\GenAiLaravel\ContentBlock;
use Bherila\GenAiLaravel\Contracts\GenAiClient;
use Bherila\GenAiLaravel\GenAiRequest;
use Bherila\GenAiLaravel\Schema;
use Bherila\GenAiLaravel\ToolChoice;
use Bherila\GenAiLaravel\ToolConfig;
use Bherila\GenAiLaravel\ToolDefinition;
use Orchestra\Testbench\TestCase;

/**
 * Opt-in smoke tests that talk to the real provider APIs.
 *
 * Mocked HTTP tests pin the wire format this package *sends*; they cannot tell
 * you that a default model ID has been retired or that a provider changed the
 * shape it accepts. These tests do, at the cost of needing credentials — so they
 * are excluded from the default test suite and skip themselves when a provider
 * is not configured.
 *
 *   GENAI_LIVE_TESTS=1 GEMINI_API_KEY=… vendor/bin/phpunit --testsuite Live
 *
 * Set GENAI_LIVE_PROVIDERS to a comma-separated subset (e.g. "gemini,anthropic")
 * to narrow the run further.
 */
class ProviderSmokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (self::env('GENAI_LIVE_TESTS') === '') {
            $this->markTestSkipped('Live tests are opt-in; set GENAI_LIVE_TESTS=1 to run them.');
        }
    }

    public function test_gemini_answers_a_trivial_prompt(): void
    {
        $this->assertAnswersTrivialPrompt($this->gemini());
    }

    public function test_gemini_lists_call_ready_model_ids(): void
    {
        $client = $this->gemini();

        $models = $client->listModels();
        $this->assertNotEmpty($models, 'Gemini returned no models.');

        foreach ($models as $model) {
            $this->assertStringStartsNotWith(
                'models/',
                $model->id,
                'listModels() must return call-ready IDs, not resource names.',
            );
        }
    }

    public function test_gemini_round_trips_an_uploaded_file(): void
    {
        $client = $this->gemini();

        $fileRef = $client->uploadFile("Widget revenue for Q3 was 42 dollars.\n", 'text/plain', 'genai-live-smoke.txt');
        $this->assertIsString($fileRef, 'Gemini File API upload returned no reference.');

        try {
            $text = $client->extractText(
                $client->converseWithFileRef($fileRef, 'text/plain', 'What was the Q3 widget revenue? Answer with the number only.'),
            );
            $this->assertStringContainsString('42', $text);
        } finally {
            $client->deleteFile($fileRef);
        }
    }

    public function test_anthropic_answers_a_trivial_prompt(): void
    {
        $this->assertAnswersTrivialPrompt($this->anthropic());
    }

    public function test_anthropic_round_trips_an_uploaded_file(): void
    {
        $client = $this->anthropic();

        $fileRef = $client->uploadFile("Widget revenue for Q3 was 42 dollars.\n", 'text/plain', 'genai-live-smoke.txt');
        $this->assertIsString($fileRef, 'Anthropic Files API upload returned no reference.');

        try {
            $text = $client->extractText(
                $client->converseWithFileRef($fileRef, 'text/plain', 'What was the Q3 widget revenue? Answer with the number only.'),
            );
            $this->assertStringContainsString('42', $text);
        } finally {
            $client->deleteFile($fileRef);
        }
    }

    public function test_meta_answers_a_trivial_prompt(): void
    {
        $this->assertAnswersTrivialPrompt($this->meta());
    }

    public function test_meta_lists_the_configured_model(): void
    {
        $client = $this->meta();

        $ids = array_map(fn ($model) => $model->id, $client->listModels());

        $this->assertContains($client->model(), $ids, 'The configured Meta model is not in /v1/models.');
    }

    /**
     * Meta accepts only `tool_choice: auto`, so a forced choice is served by
     * prompting. This is the check that the prompt actually produces the call,
     * and that the result closes the loop.
     */
    public function test_meta_serves_a_forced_tool_call_and_closes_the_loop(): void
    {
        $this->assertToolRoundTrip($this->meta());
    }

    public function test_gemini_tool_round_trip(): void
    {
        $this->assertToolRoundTrip($this->gemini());
    }

    public function test_anthropic_tool_round_trip(): void
    {
        $this->assertToolRoundTrip($this->anthropic());
    }

    public function test_bedrock_tool_round_trip(): void
    {
        $this->assertToolRoundTrip($this->bedrock());
    }

    private function assertToolRoundTrip(GenAiClient $client): void
    {
        $tools = [new ToolDefinition('get_weather', 'Current weather for a city', Schema::object(['city' => Schema::string()], ['city']))];
        $messages = [['role' => 'user', 'content' => [ContentBlock::text('What is the weather in Boston? Use get_weather, then report the temperature in Celsius using digits.')]]];

        $response = GenAiRequest::with($client)->messages($messages)->tools(new ToolConfig($tools, ToolChoice::tool('get_weather')))->generate();
        $call = $response->toolCallByName('get_weather');
        $this->assertNotNull($call, 'The prompted tool choice produced no call: '.json_encode($response->raw));

        $messages[] = $response->assistantMessage();
        $messages[] = ['role' => 'user', 'content' => [ContentBlock::toolResultFor($call, ['temp_c' => 12, 'sky' => 'clear'])]];
        $final = GenAiRequest::with($client)->messages($messages)->tools(new ToolConfig($tools, ToolChoice::auto()))->generate();

        $this->assertStringContainsString('12', $final->text);
    }

    public function test_meta_round_trips_an_uploaded_pdf(): void
    {
        $client = $this->meta();

        $fileRef = $client->uploadFile(self::pdfSaying('Widget revenue for Q3 was 42 dollars.'), 'application/pdf', 'genai-live-smoke.pdf');

        try {
            $text = $client->extractText(
                $client->converseWithFileRef($fileRef, 'application/pdf', 'What was the Q3 widget revenue? Answer with the number only.'),
            );
            $this->assertStringContainsString('42', $text);
        } finally {
            $client->deleteFile($fileRef);
        }
    }

    public function test_bedrock_answers_a_trivial_prompt(): void
    {
        $this->assertAnswersTrivialPrompt($this->bedrock());
    }

    /**
     * The configured default model must still exist — this is the check that a
     * mocked suite structurally cannot make.
     */
    private function assertAnswersTrivialPrompt(GenAiClient $client): void
    {
        $response = GenAiRequest::with($client)
            ->system('Answer with a single digit and nothing else.')
            ->prompt('What is 2 + 2?')
            ->generate();

        $this->assertStringContainsString('4', $response->text, sprintf(
            '%s/%s returned no usable answer: %s',
            $client->provider(),
            $client->model(),
            json_encode($response->raw),
        ));
        $this->assertGreaterThan(0, $response->usage->outputTokens);
    }

    private function gemini(): GeminiClient
    {
        $key = $this->credentialsFor('gemini', 'GEMINI_API_KEY');

        return new GeminiClient(
            apiKey: $key,
            model: self::env('GEMINI_MODEL') ?: 'gemini-3.6-flash',
            // Text answers, not JSON — the default MIME forcing would wrap them.
            responseMimeType: null,
        );
    }

    /**
     * Settles the open question in #24: does Converse apply its five-document
     * ceiling per message or across the whole request?
     *
     * AWS documents the restriction on a single Message's content array, so
     * six documents spread over two messages should be accepted. If that is
     * wrong, Bedrock answers with a ValidationException and the failure
     * message below says so in as many words — at which point the aggregate
     * check removed in #54 should come back.
     *
     * Deliberately small documents: this asks a question about counting, not
     * about bytes.
     */
    public function test_bedrock_accepts_six_documents_spread_across_two_messages(): void
    {
        $client = $this->bedrock();

        $document = static fn (int $n): ContentBlock => ContentBlock::document(
            base64_encode("Document {$n}. The answer for document {$n} is {$n}."),
            'text/plain',
            "doc-{$n}.txt",
        );

        try {
            $response = $client->converse('', [
                ['role' => 'user', 'content' => [
                    $document(1), $document(2), $document(3),
                    ContentBlock::text('Here are the first three documents.'),
                ]],
                ['role' => 'assistant', 'content' => [ContentBlock::text('Noted.')]],
                ['role' => 'user', 'content' => [
                    $document(4), $document(5), $document(6),
                    ContentBlock::text('How many documents have I sent in total? Answer with the number alone.'),
                ]],
            ]);
        } catch (\Throwable $e) {
            $this->fail(
                'Converse refused six documents spread across two messages: '.$e->getMessage()
                ."\n\nIf this is a ValidationException about the document count, the ceiling is "
                .'per request after all, and the aggregate check removed in #54 should be restored '
                .'(see issue #24).',
            );
        }

        // Not throwing is the result: Converse accepted six documents across
        // two messages. The answer itself only confirms the model saw them.
        $this->assertNotSame('', trim($client->extractText($response)), 'Converse accepted the request but returned no text.');
    }

    private function anthropic(): AnthropicClient
    {
        $key = $this->credentialsFor('anthropic', 'ANTHROPIC_API_KEY');

        return new AnthropicClient(
            apiKey: $key,
            model: self::env('ANTHROPIC_MODEL') ?: 'claude-sonnet-4-6',
        );
    }

    private function meta(): MetaClient
    {
        $key = $this->credentialsFor('meta', 'META_API_KEY');

        return new MetaClient(
            apiKey: $key,
            model: self::env('META_MODEL') ?: MetaClient::DEFAULT_MODEL,
        );
    }

    /**
     * A one-page PDF whose only content is one line of text: enough for a model to
     * read, built here so the suite ships no binary fixture.
     */
    private static function pdfSaying(string $line): string
    {
        $stream = 'BT /F1 18 Tf 72 720 Td ('.addcslashes($line, '()\\').') Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }

    private function bedrock(): BedrockClient
    {
        $key = $this->credentialsFor('bedrock', 'BEDROCK_API_KEY');

        return new BedrockClient(
            apiKey: $key,
            modelId: self::env('BEDROCK_MODEL') ?: 'us.anthropic.claude-haiku-4-5-20251001-v1:0',
            region: self::env('BEDROCK_REGION') ?: 'us-east-1',
        );
    }

    /**
     * Skips the calling test unless this provider is both selected and credentialed.
     */
    private function credentialsFor(string $provider, string $keyVar): string
    {
        $selected = self::env('GENAI_LIVE_PROVIDERS');
        if ($selected !== '') {
            $names = array_map(trim(...), explode(',', $selected));
            if (! in_array($provider, $names, true)) {
                $this->markTestSkipped("Live tests for {$provider} were not selected via GENAI_LIVE_PROVIDERS.");
            }
        }

        $key = self::env($keyVar);
        if ($key === '') {
            $this->markTestSkipped("Live tests for {$provider} need {$keyVar}.");
        }

        return $key;
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
