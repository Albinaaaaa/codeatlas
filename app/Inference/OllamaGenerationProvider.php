<?php

namespace App\Inference;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

final class OllamaGenerationProvider implements GenerationProvider
{
    private const METRICS = ['prompt_eval_count', 'eval_count', 'total_duration', 'load_duration', 'prompt_eval_duration', 'eval_duration'];

    public static function endpoint(): string
    {
        $url = config('services.ollama.url');
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('Invalid OLLAMA_URL. Configure an HTTP(S) Ollama endpoint.');
        }

        return rtrim($url, '/');
    }

    public function generate(#[\SensitiveParameter] GenerationRequest $request): GenerationResult
    {
        $url = self::endpoint();
        $options = $this->options($request);
        $store = config('services.ollama.lock_store') ?: config('cache.default');
        if (app()->isProduction() && in_array($store, ['array', 'null'], true)) {
            throw new InvalidArgumentException('Production Ollama inference requires a cache store shared by all application and queue processes.');
        }
        $cacheStore = Cache::store($store)->getStore();
        if (! $cacheStore instanceof LockProvider) {
            throw new InvalidArgumentException('The configured Ollama lock store must support atomic locks.');
        }
        $ttl = $request->timeoutSeconds + 60;
        $configuredWait = config('services.ollama.lock_wait_seconds');
        $wait = $request->lockWaitSeconds ?? (is_numeric($configuredWait) && (int) $configuredWait > 0 ? (int) $configuredWait : $ttl);

        // AiJudge uses the same resource lock around its own independent transport.
        return $cacheStore->lock('codeatlas:ollama-inference', $ttl)
            ->block($wait, fn () => $this->request($request, $url, $options));
    }

    /** @return array<string,int|float> */
    private function options(GenerationRequest $request): array
    {
        $allowed = ['temperature', 'seed', 'top_k', 'top_p', 'repeat_penalty', 'repeat_last_n'];
        if (array_diff(array_keys($request->options), $allowed) !== []) {
            throw new InvalidArgumentException('Unsupported Ollama generation option.');
        }
        foreach ($request->options as $key => $value) {
            $valid = match ($key) {
                'temperature' => is_finite((float) $value) && $value >= 0,
                'seed', 'repeat_last_n' => is_int($value) && $value >= 0,
                'top_k' => is_int($value) && $value > 0,
                'top_p' => $value >= 0 && $value <= 1,
                'repeat_penalty' => is_finite((float) $value) && $value >= 0.000001,
                default => false,
            };
            if (! $valid) {
                throw new InvalidArgumentException('Invalid Ollama generation option: '.$key.'.');
            }
        }

        return array_diff_key($request->options, ['repeat_last_n' => true]) + [
            'num_ctx' => $request->contextWindowTokens ?? throw new InvalidArgumentException('Ollama requires a context window.'),
            'num_predict' => $request->maxOutputTokens,
        ] + array_intersect_key($request->options, ['repeat_last_n' => true]);
    }

    /** @param array<string,int|float> $options */
    private function request(#[\SensitiveParameter] GenerationRequest $request, string $url, array $options): GenerationResult
    {
        $started = hrtime(true);
        $failure = function (string $message, string $kind, ?int $generationStarted = null, array $modelMetadata = [], ?array $partialResponse = null) use ($started): GenerationException {
            return new GenerationException($message, $kind, $generationStarted !== null,
                $generationStarted === null ? null : $this->elapsed($generationStarted), $this->elapsed($started),
                match ($kind) {
                    'connection' => 'Ollama is unavailable or the inference request timed out.',
                    'empty_answer' => 'Ollama returned an empty answer.',
                    'incomplete' => 'Ollama returned an incomplete answer.',
                    default => 'Ollama could not complete the inference request.',
                },
                ['model' => $modelMetadata] + ($partialResponse === null ? [] : ['response' => $partialResponse]));
        };

        $client = Http::baseUrl($url)->acceptJson()->connectTimeout($request->connectTimeoutSeconds)->withoutRedirecting();
        try {
            $inspection = $client->timeout(min(10, $request->timeoutSeconds))->post('/api/show', ['model' => $request->model]);
        } catch (ConnectionException) {
            throw $failure('Ollama model inspection failed: connection failure or timeout.', 'connection');
        }
        $metadata = $this->object($inspection, 'model inspection', $failure);
        $template = $metadata['template'] ?? null;
        $system = $metadata['system'] ?? null;
        if (! is_string($template) || trim($template) === '' || ($system !== null && ! is_string($system))) {
            throw $failure('Invalid Ollama model metadata: prompt template or system metadata is unavailable or malformed.', 'invalid_response');
        }
        $info = $metadata['model_info'] ?? null;
        if (! is_array($info) || $info === []) {
            throw $failure('Invalid Ollama model metadata: model_info is unavailable.', 'invalid_response');
        }
        $capabilities = $metadata['capabilities'] ?? null;
        if ($capabilities !== null && (! is_array($capabilities) || ! in_array('completion', $capabilities, true))) {
            throw $failure('The requested model does not advertise completion support.', 'model_unavailable');
        }
        $limits = [];
        foreach ($info as $key => $value) {
            if (str_ends_with((string) $key, '.context_length') && is_int($value) && $value > 0) {
                $limits[] = $value;
            }
        }
        $declaredLimit = $limits === [] ? null : min($limits);
        $modelMetadata = ['declared_context_limit' => $declaredLimit,
            'context_limit_status' => $declaredLimit === null ? 'unknown' : 'validated_against_requested_num_ctx',
            'capabilities' => $capabilities === null ? null : array_values(array_filter($capabilities, is_string(...))),
            'template_sha256' => hash('sha256', $template), 'system_sha256' => $system === null ? null : hash('sha256', $system)];
        if ($declaredLimit !== null && $options['num_ctx'] > $declaredLimit) {
            throw $failure('Requested num_ctx exceeds the declared model context limit; no automatic reduction or model substitution is allowed.', 'context_limit', modelMetadata: $modelMetadata);
        }

        $generationStarted = hrtime(true);
        $generationFailure = fn (string $message, string $kind, ?array $partialResponse = null) => $failure(
            $message, $kind, $generationStarted, $modelMetadata, $partialResponse,
        );
        try {
            $response = $client->timeout($request->timeoutSeconds)->post('/api/generate', [
                'model' => $request->model, 'prompt' => $request->prompt, 'stream' => false, 'raw' => false, 'options' => $options,
            ]);
        } catch (ConnectionException) {
            throw $generationFailure('Ollama generation failed: connection failure or timeout.', 'connection');
        }
        $inferenceMs = $this->elapsed($generationStarted);
        $data = $this->object($response, 'generation', $generationFailure);
        // Only the research facade consumes partial output. Keep arbitrary response fields out of exceptions.
        $partialResponse = array_filter(array_intersect_key($data, array_flip(['model', 'done', 'done_reason', 'response', ...self::METRICS])),
            fn ($value) => is_scalar($value) || $value === null);
        if (($data['done'] ?? null) !== true || ! is_string($data['model'] ?? null) || ! is_string($data['response'] ?? null)) {
            throw $generationFailure('Incomplete or malformed Ollama generation response.', 'incomplete', $partialResponse);
        }
        if ($data['model'] !== $request->model) {
            throw $generationFailure('Returned model does not match the requested model.', 'invalid_response', $partialResponse);
        }
        if (trim($data['response']) === '') {
            throw $generationFailure('Ollama returned an empty answer.', 'empty_answer', $partialResponse);
        }
        $reason = $data['done_reason'] ?? null;
        if ($reason !== null && ! is_string($reason)) {
            throw $generationFailure('Invalid Ollama completion reason.', 'invalid_response', $partialResponse);
        }
        $metrics = [];
        foreach (self::METRICS as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null && (! is_int($value) || $value < 0)) {
                throw $generationFailure('Invalid Ollama metric: '.$field.'.', 'invalid_response', $partialResponse);
            }
            $metrics[$field] = $value;
        }

        return new GenerationResult($request->model, $data['model'], $data['response'],
            match ($reason) {
                'stop' => 'complete', 'length' => 'truncated', default => 'unknown',
            }, $reason, $metrics['prompt_eval_count'], $metrics['eval_count'], totalTokens: null,
            inferenceWallMs: $inferenceMs, nativeDurationNs: $metrics['total_duration'], providerWallMs: $this->elapsed($started),
            providerMetadata: ['model' => $modelMetadata, 'metrics' => $metrics]);
    }

    /**
     * @param  Closure(string, string): GenerationException  $failure
     * @return array<string,mixed>
     */
    private function object(#[\SensitiveParameter] Response $response, string $stage, Closure $failure): array
    {
        if (! $response->successful()) {
            throw $failure('Ollama '.$stage.' returned HTTP '.$response->status().'. Verify service availability and that the requested model is installed.', 'http_error');
        }
        $data = $response->json();
        if (! is_array($data) || array_is_list($data) || array_key_exists('error', $data)) {
            throw $failure('Invalid JSON object or error response from Ollama '.$stage.'.', 'invalid_response');
        }

        return $data;
    }

    private function elapsed(int $started): float
    {
        return round((hrtime(true) - $started) / 1_000_000, 3);
    }
}
