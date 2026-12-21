<?php

namespace Tests\Feature\Inference;

use App\Inference\GenerationException;
use App\Inference\GenerationProviderResolver;
use App\Inference\GenerationRequest;
use App\Inference\OllamaGenerationProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class GenerationProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ollama.url' => 'http://ollama.test:11434', 'services.ollama.lock_store' => 'array']);
    }

    private function request(array $options = ['seed' => 42]): GenerationRequest
    {
        return new GenerationRequest('qwen2.5-coder:7b', 'Prepared text', 64, 4096, $options, 11, 2, 1);
    }

    #[DataProvider('completionReasons')]
    public function test_generation_keeps_provider_limits_lock_and_nullable_usage(?string $reason, string $status): void
    {
        $provider = app(GenerationProviderResolver::class)->resolve('ollama');
        $this->assertInstanceOf(OllamaGenerationProvider::class, $provider);
        $cache = Cache::store('array')->getStore();
        Http::fake(function (Request $request, array $transport) use ($reason, $cache) {
            $this->assertFalse($cache->lock('codeatlas:ollama-inference', 30)->get());
            $this->assertSame(2, $transport['connect_timeout']);
            $this->assertFalse($transport['allow_redirects']);
            if (str_ends_with($request->url(), '/api/show')) {
                $this->assertSame(['model' => 'qwen2.5-coder:7b'], $request->data());
                $this->assertSame(10, $transport['timeout']);

                return Http::response(['model_info' => ['qwen2.context_length' => 8192], 'template' => '{{ .Prompt }}']);
            }
            $this->assertSame(11, $transport['timeout']);
            $this->assertSame([
                'model' => 'qwen2.5-coder:7b', 'prompt' => 'Prepared text', 'stream' => false, 'raw' => false,
                'options' => ['seed' => 42, 'num_ctx' => 4096, 'num_predict' => 64],
            ], $request->data());

            return Http::response(['model' => 'qwen2.5-coder:7b', 'done' => true, 'done_reason' => $reason,
                'response' => 'Answer.', 'eval_count' => 0, 'extra' => 'private-marker']);
        });
        $result = $provider->generate($this->request());
        $this->assertSame($status, $result->completion);
        $this->assertSame($reason, $result->stopReason);
        $this->assertSame('Answer.', $result->text);
        $this->assertSame('qwen2.5-coder:7b', $result->requestedModel);
        $this->assertSame($result->requestedModel, $result->returnedModel);
        $this->assertNull($result->inputTokens);
        $this->assertSame(0, $result->outputTokens);
        $this->assertNull($result->totalTokens);
        $this->assertNull($result->nativeDurationNs);
        $this->assertStringNotContainsString('private-marker', json_encode($result->providerMetadata, JSON_THROW_ON_ERROR));
        Http::assertSentCount(2);
        $lock = $cache->lock('codeatlas:ollama-inference', 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public static function completionReasons(): array
    {
        return [['stop', 'complete'], ['length', 'truncated'], [null, 'unknown']];
    }

    public function test_resolver_rejects_unregistered_ids_and_adapter_rejects_unknown_options(): void
    {
        $resolver = app(GenerationProviderResolver::class);
        try {
            $resolver->resolve(OllamaGenerationProvider::class);
            $this->fail('A class name must not select a provider.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Unsupported generation provider.', $error->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Ollama generation option.');
        $resolver->resolve('ollama')->generate($this->request(['num_predict' => 9999]));
    }

    public function test_failed_http_request_releases_lock_and_keeps_raw_error_private(): void
    {
        Http::fake(['*/api/show' => Http::response(['error' => 'private-marker'], 404)]);
        $cache = Cache::store('array')->getStore();
        try {
            app(GenerationProviderResolver::class)->resolve('ollama')->generate($this->request());
            $this->fail('Expected model inspection to fail.');
        } catch (GenerationException $error) {
            $this->assertFalse($error->submissionAttempted);
            $this->assertNull($error->inferenceWallMs);
            $this->assertStringNotContainsString('private-marker', $error->getMessage());
            $this->assertStringNotContainsString('private-marker', json_encode($error->providerMetadata, JSON_THROW_ON_ERROR));
        }
        Http::assertSentCount(1);
        $lock = $cache->lock('codeatlas:ollama-inference', 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }
}
