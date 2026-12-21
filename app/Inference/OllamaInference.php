<?php

namespace App\Inference;

use App\ContextBuilding\BuildContext;
use InvalidArgumentException;

final class OllamaInference
{
    private const MODELS = ['qwen2.5-coder:1.5b', 'qwen2.5-coder:7b', 'qwen2.5-coder:14b'];

    public function __construct(private readonly BuildContext $builder, private readonly OllamaGenerationProvider $provider) {}

    /** @return array<string, mixed> */
    public function prepare(int $revisionId, #[\SensitiveParameter] string $question, string $method, string $model): array
    {
        $started = hrtime(true);
        if (! in_array($model, self::MODELS, true)) {
            throw new InvalidArgumentException('Supported models: qwen2.5-coder:1.5b, qwen2.5-coder:7b, qwen2.5-coder:14b.');
        }
        OllamaGenerationProvider::endpoint();
        $timeout = $this->positive('thesis.inference.timeout_seconds');
        $connectTimeout = $this->positive('thesis.inference.connect_timeout_seconds');
        $contextStarted = hrtime(true);
        $context = $this->builder->build($revisionId, $question, $method, $model);
        $contextMs = $this->elapsed($contextStarted);
        $options = [
            'temperature' => $this->number('thesis.generation.temperature', 0),
            'seed' => $this->integer('thesis.generation.seed', 0),
            'top_k' => $this->positive('thesis.generation.top_k'),
            'top_p' => $this->number('thesis.generation.top_p', 0, 1),
            'repeat_penalty' => $this->number('thesis.generation.repeat_penalty', 0.000001),
            'num_ctx' => $context['limits']['context_window_tokens'],
            'num_predict' => $context['limits']['max_output_tokens'],
        ];
        $configuration = config('thesis');
        $attempt = ['context' => $context, 'generation_options' => $options, 'protocol_configuration' => $configuration,
            'model_metadata' => [], 'submission_attempted' => false, 'stage' => 'model_inspection',
            'request' => ['stream' => false, 'raw' => false, 'timeout_seconds' => $timeout, 'connect_timeout_seconds' => $connectTimeout],
            'timings_ms' => ['context_construction' => $contextMs, 'inference_wall' => null, 'total_wall' => null], '_started' => $started];

        return $attempt;
    }

    /**
     * @param  array{prompt_sha256: string, prompt_eval_count: int}|null  $recoveryTokenEvidence
     * @return array<string, mixed>
     */
    public function ask(int $revisionId, #[\SensitiveParameter] string $question, string $method, string $model,
        ?int $lockWaitSeconds = null, ?int $maxOutputTokens = null, ?int $timeoutSeconds = null, ?array $recoveryTokenEvidence = null,
        ?int $recoverySeed = null): array
    {
        $attempt = $this->prepare($revisionId, $question, $method, $model);
        if ($recoverySeed !== null) {
            if ($recoverySeed < 0 || $maxOutputTokens === null) {
                throw new InvalidArgumentException('Recovery sampling requires a non-negative seed and an explicit output allowance.');
            }
            // A greedy retry can reproduce the same loop even with a larger output allowance.
            $attempt['generation_options']['temperature'] = max(0.2, $attempt['generation_options']['temperature']);
            $attempt['generation_options']['seed'] = $recoverySeed;
            $attempt['generation_options']['repeat_penalty'] = max(1.2, $attempt['generation_options']['repeat_penalty']);
            $attempt['generation_options']['repeat_last_n'] = 256;
        }
        if ($maxOutputTokens !== null) {
            $context = &$attempt['context'];
            $available = $context['limits']['context_window_tokens'] - $context['token_usage']['prompt_with_margin_tokens'];
            if ($recoveryTokenEvidence !== null) {
                if (! hash_equals($context['prompt_hash'], $recoveryTokenEvidence['prompt_sha256']) || $recoveryTokenEvidence['prompt_eval_count'] < 1) {
                    throw new InvalidArgumentException('Recovery token evidence must match the unchanged prompt and contain a positive measured token count.');
                }
                // A verified prior measurement avoids treating the conservative byte estimate as the actual token count.
                $measured = $recoveryTokenEvidence['prompt_eval_count'];
                $margin = intdiv($measured * $context['limits']['safety_margin_percent'] + 99, 100);
                $available = $context['limits']['context_window_tokens'] - $measured - $margin - $context['limits']['chat_template_allowance_tokens'];
                $attempt['request']['recovery_token_evidence'] = $recoveryTokenEvidence;
            }
            if ($maxOutputTokens < $attempt['generation_options']['num_predict'] || $available < $attempt['generation_options']['num_predict']) {
                throw new InvalidArgumentException('Recovery output must preserve the original output reserve and context window.');
            }
            $output = min($maxOutputTokens, $available);
            $attempt['generation_options']['num_predict'] = $output;
            $context['limits']['max_output_tokens'] = $output;
            $context['token_usage']['reserved_output_tokens'] = $output;
            $context['token_usage']['total_reserved_tokens'] = $context['token_usage']['prompt_with_margin_tokens'] + $output;
            unset($context);
        }
        if ($timeoutSeconds !== null) {
            if ($timeoutSeconds < $attempt['request']['timeout_seconds']) {
                throw new InvalidArgumentException('Recovery timeout must not reduce the original timeout.');
            }
            $attempt['request']['timeout_seconds'] = $timeoutSeconds;
        }
        $context = $attempt['context'];
        $options = $attempt['generation_options'];
        $request = new GenerationRequest($model, $context['prompt'], $options['num_predict'], $options['num_ctx'],
            array_diff_key($options, ['num_ctx' => true, 'num_predict' => true]),
            $attempt['request']['timeout_seconds'], $attempt['request']['connect_timeout_seconds'], $lockWaitSeconds);
        $preparationMs = $this->elapsed($attempt['_started']);
        try {
            $result = $this->provider->generate($request);
        } catch (GenerationException $failure) {
            $attempt['stage'] = $failure->submissionAttempted ? 'generation' : 'model_inspection';
            $attempt['submission_attempted'] = $failure->submissionAttempted;
            $attempt['model_metadata'] = $failure->providerMetadata['model'];
            if (isset($failure->providerMetadata['response'])) {
                $attempt['response'] = $failure->providerMetadata['response'];
            }
            $attempt['timings_ms']['inference_wall'] = $failure->inferenceWallMs;
            $attempt['timings_ms']['total_wall'] = round($preparationMs + $failure->providerWallMs, 3);
            unset($attempt['_started']);

            throw new OllamaInferenceException($failure->getMessage(), $attempt);
        }

        $metrics = $result->providerMetadata['metrics'];
        $unavailable = array_keys(array_filter($metrics, fn ($value) => $value === null));
        $actual = $metrics['prompt_eval_count'];
        $estimated = $context['token_usage']['prompt_tokens'];
        $actualFits = $actual === null ? null : $actual + $options['num_predict'] <= $options['num_ctx'];

        return ['requested_model' => $model, 'returned_model' => $result->returnedModel,
            'revision_id' => $context['revision_id'], 'revision_identifier' => $context['revision_identifier'], 'revision_fingerprint' => $context['revision_fingerprint'],
            'method' => $method, 'question' => $question, 'protocol_version' => $context['protocol_version'],
            'prompt_template_version' => $context['prompt_template_version'], 'prompt' => $context['prompt'], 'prompt_hash' => $context['prompt_hash'],
            'answer' => $result->text, 'selected_chunks' => $context['selected_chunks'], 'rejected_chunks' => $context['rejected_chunks'],
            'selected_context' => $context['selected_context'], 'protocol_configuration' => $attempt['protocol_configuration'], 'submission_attempted' => true,
            'estimated_token_usage' => $context['token_usage'], 'actual_metrics' => $metrics, 'metrics_unavailable' => $unavailable,
            'duration_unit' => 'nanoseconds',
            'timings_ms' => ['context_construction' => $attempt['timings_ms']['context_construction'], 'inference_wall' => $result->inferenceWallMs, 'total_wall' => round($preparationMs + $result->providerWallMs, 3)],
            'token_comparison' => ['estimated_prompt_tokens' => $estimated, 'actual_prompt_tokens' => $actual,
                'estimated_minus_actual' => $actual === null ? null : $estimated - $actual,
                'actual_prompt_plus_output_reserve_fits_num_ctx' => $actualFits],
            'completion' => ['status' => $result->completion, 'done' => true, 'stop_reason' => $result->stopReason],
            'generation_options' => $options, 'context_limits' => $context['limits'],
            'request' => $attempt['request'], 'model_metadata' => $result->providerMetadata['model']];
    }

    private function positive(string $key): int
    {
        return $this->integer($key, 1);
    }

    private function integer(string $key, int $minimum): int
    {
        $value = config($key);
        if (! is_int($value) || $value < $minimum) {
            throw new InvalidArgumentException($key.' must be an integer greater than or equal to '.$minimum.'.');
        }

        return $value;
    }

    private function number(string $key, float $minimum, ?float $maximum = null): int|float
    {
        $value = config($key);
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
            || $value < $minimum || ($maximum !== null && $value > $maximum)) {
            throw new InvalidArgumentException('Invalid generation option: '.$key.'.');
        }

        return $value;
    }

    private function elapsed(int $started): float
    {
        return round((hrtime(true) - $started) / 1_000_000, 3);
    }
}
