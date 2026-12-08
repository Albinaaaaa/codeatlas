<?php

namespace App\Research;

use App\Inference\OllamaInference;
use App\Inference\OllamaInferenceException;
use App\Models\ThesisExperimentAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class RunExperiments
{
    private const VERSION = 'sequential-matrix-v1';

    private const MODELS = ['qwen2.5-coder:1.5b', 'qwen2.5-coder:7b', 'qwen2.5-coder:14b'];

    private const METHODS = ['baseline', 'keyword', 'structure_aware'];

    public function __construct(private readonly DatasetValidator $validator,
        private readonly OllamaInference $inference, private readonly RecordExperiment $records) {}

    /**
     * Limit counts actual attempts, not questions or already successful cases.
     * Callbacks receive only public progress metadata; stop is checked between cases.
     *
     * @param  callable(array<string, mixed>): void|null  $progress
     * @param  callable(): bool|null  $stop
     * @param  array<string, array{ollama_version: ?string, model_digest: ?string}>|null  $expectedModelProvenance
     * @param  callable(array<string, array{ollama_version: ?string, model_digest: ?string}>): void|null  $onPrepared
     * @return array<string, mixed>
     */
    public function run(string $path, int $repetitions, bool $dryRun = false, ?int $limit = null,
        bool $resume = false, ?callable $progress = null, ?callable $stop = null,
        ?string $expectedExperimentId = null, ?array $expectedModelProvenance = null, bool $retryFailed = true,
        ?callable $onPrepared = null, ?int $retryBeforeAttemptId = null, bool $retryTruncated = true, bool $recover = false): array
    {
        if ($repetitions < 1 || ($limit !== null && $limit < 1)) {
            throw new InvalidArgumentException('Repetitions and limit must be positive integers.');
        }
        if ($retryBeforeAttemptId !== null && $retryBeforeAttemptId < 0) {
            throw new InvalidArgumentException('Retry cutoff must be a non-negative attempt ID.');
        }
        if ($recover && (! $resume || $dryRun || $expectedExperimentId === null || $retryBeforeAttemptId === null)) {
            throw new InvalidArgumentException('Recovery requires a prepared resumable experiment and a fixed retry cutoff.');
        }
        $dataset = $this->validator->validate($path);
        if ($dataset['errors'] !== []) {
            throw new InvalidArgumentException('Dataset validation failed; use thesis:dataset:validate for line and question errors.');
        }
        $configuration = config('thesis');
        if (! is_array($configuration) || ($configuration['models'] ?? null) !== self::MODELS
            || ($configuration['methods'] ?? null) !== self::METHODS) {
            throw new InvalidArgumentException('The runner requires exactly the three configured Qwen models and retrieval methods in protocol order.');
        }
        $endpoint = config('services.ollama.url');
        $cases = [];
        $questions = [];
        foreach ($dataset['questions'] as $question) {
            $questions[$question->id] = $question;
            foreach (self::METHODS as $method) {
                // Context and prompt construction are model-independent; validate once per retrieval method.
                $prepared = $this->inference->prepare(...$question->inferenceArguments($method, self::MODELS[0]));
                foreach (self::MODELS as $model) {
                    for ($repetition = 1; $repetition <= $repetitions; $repetition++) {
                        $cases[] = ['question_id' => $question->id, 'revision_id' => $question->revisionId,
                            'revision_fingerprint' => $question->fingerprint, 'model' => $model, 'method' => $method,
                            'repetition_index' => $repetition, 'prompt_sha256' => $prepared['context']['prompt_hash']];
                    }
                }
            }
        }
        // A fixed seeded ordering avoids relying on random process state or model grouping.
        usort($cases, fn (array $a, array $b): int => strcmp(
            $this->records->identityHash(['seed' => $configuration['generation']['seed'], 'case' => $a]),
            $this->records->identityHash(['seed' => $configuration['generation']['seed'], 'case' => $b])));
        $experiment = $this->records->identityHash(['runner_version' => self::VERSION, 'dataset_sha256' => $dataset['dataset_sha256'],
            'configuration' => $configuration, 'endpoint' => $endpoint, 'repetitions' => $repetitions, 'matrix' => $cases]);
        if ($expectedExperimentId !== null && ! hash_equals($expectedExperimentId, $experiment)) {
            throw new InvalidArgumentException('Prepared experiment identity changed; prepare a new experiment.');
        }
        $provenance = $dryRun ? [] : $this->provenance();
        if ($expectedModelProvenance !== null && $this->records->identityHash($expectedModelProvenance) !== $this->records->identityHash($provenance)) {
            throw new InvalidArgumentException('Model provenance changed during the experiment; prepare a new experiment.');
        }
        if (! $dryRun && $expectedExperimentId !== null) {
            foreach ($provenance as $model) {
                if ($model['model_digest'] === null || $model['ollama_version'] === null) {
                    throw new InvalidArgumentException('Verified model provenance is required to resume a prepared experiment.');
                }
            }
            foreach (ThesisExperimentAttempt::query()->where('experiment_key', $experiment)->where('status', 'successful')->lazyById(5) as $saved) {
                $savedProvenance = $saved->details()['model_provenance'] ?? null;
                if (! is_array($savedProvenance) || $this->records->identityHash($savedProvenance) !== $this->records->identityHash($provenance[$saved->requested_model] ?? [])) {
                    throw new InvalidArgumentException('Saved successful model provenance changed; the experiment cannot resume.');
                }
            }
        }
        if (! $dryRun && $onPrepared !== null) {
            $onPrepared($provenance);
        }
        $attempted = 0;
        $skipped = 0;
        $deferred = 0;
        $retryable = 0;
        $interrupted = false;
        foreach ($cases as &$case) {
            $previousStatus = null;
            $previousAttemptId = null;
            $modelProvenance = $provenance[$case['model']] ?? ['ollama_version' => null, 'model_digest' => null];
            $case['case_key'] = $this->records->identityHash(['experiment_key' => $experiment, 'case' => $case, 'model_provenance' => $modelProvenance]);
            $case['status'] = 'pending';
            $case['provenance_verified'] = $modelProvenance['model_digest'] !== null && $modelProvenance['ollama_version'] !== null;
            if (! $dryRun) {
                $history = ThesisExperimentAttempt::query()->where('case_key', $case['case_key'])->orderByDesc('id')->get(['id', 'status']);
                $case['status'] = $history->contains('status', 'successful') ? 'successful' : ($history->first()?->getAttribute('status') ?? 'pending');
                $previousStatus = $history->first()?->getAttribute('status');
                $previousAttemptId = $history->first()?->id;
                if ($case['status'] === 'successful' && ! $case['provenance_verified']) {
                    $case['status'] = 'pending';
                }
            }
            if ($dryRun) {
                continue;
            }
            if ($resume && $case['status'] === 'successful' && $case['provenance_verified']) {
                $skipped++;

                continue;
            }
            // Repeating the frozen prompt and token limit cannot fix a length-limited answer.
            if ($resume && ! $recover && ! $retryTruncated && $case['status'] === 'incomplete'
                && (ThesisExperimentAttempt::query()->findOrFail($previousAttemptId)->details()['inference']['completion']['stop_reason'] ?? null) === 'length') {
                $deferred++;

                continue;
            }
            if ($resume && in_array($case['status'], ['failed', 'incomplete'], true)
                && (! $retryFailed || ($retryBeforeAttemptId !== null && $previousAttemptId > $retryBeforeAttemptId))) {
                $deferred++;

                continue;
            }
            if ($limit !== null && $attempted >= $limit) {
                if (in_array($case['status'], ['failed', 'incomplete'], true)) {
                    $retryable++;
                }

                continue;
            }
            if (($stop !== null && $stop()) || $interrupted) {
                $interrupted = true;
                if (in_array($case['status'], ['failed', 'incomplete'], true)) {
                    $retryable++;
                }

                continue;
            }
            if (config('thesis') !== $configuration || config('services.ollama.url') !== $endpoint) {
                throw new InvalidArgumentException('Research configuration changed during execution; restart with the intended frozen configuration.');
            }
            $question = $questions[$case['question_id']];
            $recoverCase = $recover && in_array($case['status'], ['failed', 'incomplete'], true);
            $output = null;
            $timeout = null;
            $tokenEvidence = null;
            $recoverySeed = null;
            if ($recoverCase) {
                $previous = ThesisExperimentAttempt::query()->findOrFail($previousAttemptId)->details()['inference'];
                $output = ($previous['completion']['stop_reason'] ?? null) === 'length'
                    ? max($configuration['max_output_tokens'], min(4096, max(2048, ($previous['generation_options']['num_predict'] ?? 512) * 2)))
                    : max($configuration['max_output_tokens'], $previous['generation_options']['num_predict'] ?? 512);
                $timeout = max(1200, $configuration['inference']['timeout_seconds']);
                if (($previous['completion']['stop_reason'] ?? null) === 'length'
                    && ($previous['generation_options']['num_predict'] ?? 512) >= 2048) {
                    $recoverySeed = ($previous['generation_options']['seed'] + 1) % 2147483647;
                } elseif (isset($previous['generation_options']['repeat_last_n'])) {
                    $recoverySeed = $previous['generation_options']['seed'];
                }
                if (is_int($previous['actual_metrics']['prompt_eval_count'] ?? null) && $previous['actual_metrics']['prompt_eval_count'] > 0) {
                    $tokenEvidence = ['prompt_sha256' => $previous['prompt_hash'], 'prompt_eval_count' => $previous['actual_metrics']['prompt_eval_count']];
                }
                unset($previous);
            }
            try {
                $outcome = $this->inference->ask(...[...$question->inferenceArguments($case['method'], $case['model']),
                    'lockWaitSeconds' => $recoverCase ? 60 : null, 'maxOutputTokens' => $output, 'timeoutSeconds' => $timeout,
                    'recoveryTokenEvidence' => $tokenEvidence, 'recoverySeed' => $recoverySeed]);
                $actualPromptHash = $outcome['prompt_hash'];
            } catch (OllamaInferenceException $error) {
                $outcome = $error;
                $actualPromptHash = $error->attemptData()['context']['prompt_hash'] ?? null;
            }
            if ($actualPromptHash !== $case['prompt_sha256']) {
                throw new InvalidArgumentException('Prepared repository context changed during execution; stop and rebuild the experiment plan.');
            }
            // Only the insert is transactional. HTTP calls above never run in a runner transaction.
            $execution = ['experiment_key' => $experiment, 'case_key' => $case['case_key'], 'runner_version' => self::VERSION,
                'repetitions' => $repetitions, 'total_cases' => count($cases)];
            if ($recoverCase) {
                $execution['recovery'] = ['version' => $recoverySeed === null ? 'extended-limits-v1' : 'anti-repetition-v1',
                    'previous_attempt_id' => $previousAttemptId];
            }
            $record = $this->records->record($question, $outcome, (string) Str::uuid(), $case['repetition_index'], $modelProvenance, $execution);
            $attempted++;
            $case['last_attempt_status'] = $record->status;
            $case['status'] = $case['status'] === 'successful' ? 'successful' : $record->status;
            $case['attempt_id'] = $record->attempt_id;
            if ($progress !== null) {
                $progress(['experiment_id' => $experiment, 'attempted' => $attempted, 'total' => count($cases),
                    'previous_status' => $previousStatus, ...$case]);
            }
        }
        unset($case);
        $counts = array_count_values(array_column($cases, 'status'));
        $completed = $counts['successful'] ?? 0;

        return ['experiment_id' => $experiment, 'runner_version' => self::VERSION, 'dataset_sha256' => $dataset['dataset_sha256'],
            'protocol_version' => $configuration['protocol_version'], 'dry_run' => $dryRun, 'resume' => $resume,
            'model_provenance' => $provenance, 'model_provenance_verified' => ! $dryRun && count(array_filter($provenance,
                fn (array $item): bool => $item['model_digest'] !== null && $item['ollama_version'] !== null)) === count(self::MODELS),
            'case_identity_final' => ! $dryRun, 'questions' => count($questions), 'repetitions' => $repetitions,
            'total' => count($cases), 'attempted' => $attempted, 'completed' => $completed, 'failed' => $counts['failed'] ?? 0,
            'incomplete' => $counts['incomplete'] ?? 0, 'skipped' => $skipped, 'deferred' => $deferred, 'retryable' => $retryable, 'pending' => $counts['pending'] ?? 0,
            'remaining' => count($cases) - $completed, 'interrupted' => $interrupted, 'cases' => $cases];
    }

    /** @return array<string, array{ollama_version: ?string, model_digest: ?string}> */
    private function provenance(): array
    {
        $url = config('services.ollama.url');
        $client = Http::baseUrl(rtrim($url, '/'))->acceptJson()->timeout(10)->connectTimeout(3)->withoutRedirecting();
        $version = null;
        $models = [];
        try {
            $response = $client->get('/api/version');
            if ($response->successful() && is_string($response->json('version')) && trim($response->json('version')) !== '') {
                $version = $response->json('version');
            }
        } catch (ConnectionException) {
            // Unavailable metadata is null, and cannot authorize skipping a saved success.
        }
        try {
            $response = $client->get('/api/tags');
            $data = $response->json('models');
            if ($response->successful() && is_array($data)) {
                foreach ($data as $model) {
                    if (is_array($model) && in_array($model['name'] ?? null, self::MODELS, true)
                        && is_string($model['digest'] ?? null) && preg_match('/\A(?:sha256:)?[a-f0-9]{64}\z/', $model['digest'])) {
                        $models[$model['name']] = $model['digest'];
                    }
                }
            }
        } catch (ConnectionException) {
            // Model availability is still checked by the existing inference service per attempt.
        }
        $result = [];
        foreach (self::MODELS as $model) {
            $result[$model] = ['ollama_version' => $version, 'model_digest' => $models[$model] ?? null];
        }

        return $result;
    }
}
