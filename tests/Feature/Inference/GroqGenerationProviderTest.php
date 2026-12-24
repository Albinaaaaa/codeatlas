<?php

namespace Tests\Feature\Inference;

use App\Inference\GenerationException;
use App\Inference\GenerationProviderResolver;
use App\Inference\GenerationRequest;
use App\Inference\GroqGenerationProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class GroqGenerationProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[DataProvider('models')]
    public function test_chat_transport_and_normalization(string $model, array $reasoning, bool $preview): void
    {
        config(['services.groq.enabled' => true, 'services.groq.preview_enabled' => $preview, 'services.groq.key' => 'test-key']);
        $provider = app(GenerationProviderResolver::class)->resolve('groq');
        $this->assertInstanceOf(GroqGenerationProvider::class, $provider);
        Http::fake(function (Request $request, array $options) use ($model, $reasoning) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(GroqGenerationProvider::URL, $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-key'));
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(4, $options['connect_timeout']);
            $this->assertSame(50, $options['timeout']);
            $this->assertSame([
                'model' => $model, 'messages' => [
                    ['role' => 'system', 'content' => GroqGenerationProvider::SYSTEM],
                    ['role' => 'user', 'content' => 'Prepared repository evidence'],
                ],
                'max_completion_tokens' => 1500, 'stream' => false, 'tool_choice' => 'none',
                ...$reasoning,
            ], $request->data());

            return Http::response([
                'model' => $model, 'choices' => [['finish_reason' => 'stop', 'message' => [
                    'role' => 'assistant', 'content' => 'Final answer', 'reasoning' => 'discard-trace',
                ]]], 'usage' => ['prompt_tokens' => 321, 'completion_tokens' => 121, 'total_tokens' => 442],
            ]);
        });
        $result = $provider->generate($this->request($model));
        $this->assertSame('complete', $result->completion);
        $this->assertSame($model, $result->returnedModel);
        $this->assertSame('Final answer', $result->text);
        $this->assertSame([321, 121, 442], [$result->inputTokens, $result->outputTokens, $result->totalTokens]);
        $this->assertNull($result->nativeDurationNs);
        $this->assertStringNotContainsString('discard-trace', json_encode($result, JSON_THROW_ON_ERROR));
        Http::assertSentCount(1);
    }

    public static function models(): array
    {
        return [
            ['openai/gpt-oss-20b', ['reasoning_effort' => 'low', 'include_reasoning' => false], false],
            ['openai/gpt-oss-120b', ['reasoning_effort' => 'low', 'include_reasoning' => false], false],
            ['qwen/qwen3.8-27b', ['reasoning_effort' => 'none'], true],
        ];
    }

    #[DataProvider('incompleteResponses')]
    public function test_incomplete_results_keep_unknown_usage_nullable(?string $reason, ?string $answer, string $status): void
    {
        config(['services.groq.enabled' => true, 'services.groq.key' => 'test-key']);
        Http::fake([GroqGenerationProvider::URL => Http::response(['model' => 'openai/gpt-oss-20b',
            'choices' => [['finish_reason' => $reason, 'message' => ['role' => 'assistant', 'content' => $answer, 'reasoning' => 'ignored']]]])]);

        $result = app(GroqGenerationProvider::class)->generate($this->request());
        $this->assertSame($status, $result->completion);
        $this->assertSame($answer ?? '', $result->text);
        $this->assertSame([null, null, null], [$result->inputTokens, $result->outputTokens, $result->totalTokens]);
    }

    public static function incompleteResponses(): array
    {
        return [['length', null, 'truncated'], ['length', 'Partial', 'truncated'], ['stop', '', 'unknown'], ['unknown-secret', 'Partial', 'unknown']];
    }

    #[DataProvider('httpFailures')]
    public function test_http_failures_are_normalized_and_not_retried(int $status, string $code, string $kind): void
    {
        config(['services.groq.enabled' => true, 'services.groq.key' => 'test-key']);
        Http::fake([GroqGenerationProvider::URL => Http::response(['error' => ['code' => $code, 'message' => 'private-error']],
            $status, ['Retry-After' => '60000', 'Location' => 'https://redirect.invalid'])]);
        try {
            app(GroqGenerationProvider::class)->generate($this->request());
            $this->fail('Expected a safe exception.');
        } catch (GenerationException $exception) {
            $this->assertSame($kind, $exception->kind);
            $this->assertTrue($exception->submissionAttempted);
            $this->assertStringNotContainsString('private-error', $exception->getMessage().$exception->userMessage);
            $this->assertSame($status === 429 ? ['retry_after' => 3600] : [], $exception->providerMetadata);
        }
        Http::assertSentCount(1);
    }

    public static function httpFailures(): array
    {
        return [[401, 'invalid_api_key', 'credentials'], [404, 'unlisted', 'model_unavailable'],
            [429, 'rate_limit_exceeded', 'rate_limit'], [400, 'context_length_exceeded', 'context_limit'],
            [503, 'provider_unavailable', 'unavailable'], [302, '', 'invalid_response']];
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_responses_are_rejected(array $body): void
    {
        config(['services.groq.enabled' => true, 'services.groq.key' => 'test-key']);
        Http::fake([GroqGenerationProvider::URL => Http::response($body)]);
        try {
            app(GroqGenerationProvider::class)->generate($this->request());
            $this->fail('Expected a safe exception.');
        } catch (GenerationException $exception) {
            $this->assertSame('invalid_response', $exception->kind);
        }
    }

    public static function invalidResponses(): array
    {
        $message = ['role' => 'assistant', 'content' => 'Final'];

        return [
            [[]],
            [['model' => 'wrong', 'choices' => [['message' => $message]]]],
            [['model' => 'openai/gpt-oss-20b', 'choices' => [['message' => ['content' => '<think>private</think>Answer'] + $message]]]],
            [['model' => 'openai/gpt-oss-20b', 'choices' => [['message' => $message + ['tool_calls' => [['id' => 'tool']]]]]]],
        ];
    }

    public function test_disabled_keyless_preview_and_unsupported_options_do_not_send(): void
    {
        Http::fake();
        $provider = app(GroqGenerationProvider::class);
        foreach ([
            [false, 'test-key', $this->request(), 'unavailable'],
            [true, '', $this->request(), 'unavailable'],
            [true, 'test-key', $this->request('qwen/qwen3.8-27b'), 'model_unavailable'],
            [true, 'test-key', $this->request('unknown'), 'model_unavailable'],
            [true, 'test-key', new GenerationRequest('openai/gpt-oss-20b', 'Prompt', 1500, 7000, ['num_ctx' => 7000], 50, 4), 'unsupported_options'],
        ] as [$enabled, $key, $request, $kind]) {
            config(['services.groq.enabled' => $enabled, 'services.groq.key' => $key, 'services.groq.preview_enabled' => false]);
            try {
                $provider->generate($request);
                $this->fail('Expected a safe exception.');
            } catch (GenerationException $exception) {
                $this->assertFalse($exception->submissionAttempted);
                $this->assertSame($kind, $exception->kind);
            }
        }
        Http::assertNothingSent();
    }

    private function request(string $model = 'openai/gpt-oss-20b'): GenerationRequest
    {
        return new GenerationRequest($model, 'Prepared repository evidence', 1500, 7000, [], 50, 4);
    }
}
