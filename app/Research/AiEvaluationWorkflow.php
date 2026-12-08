<?php

namespace App\Research;

use App\Jobs\GradeResearchAnswerJob;
use App\Models\AiEvaluation;
use App\Models\AiEvaluationReview;
use App\Models\AiEvaluationRun;
use App\Models\ResearchExperiment;
use App\Models\ThesisExperimentAttempt;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class AiEvaluationWorkflow
{
    public function __construct(private readonly AiJudge $judge, private readonly AiEvaluationInput $input,
        private readonly ManualEvaluation $manual) {}

    /** @return array{attempts: list<int>, counts: array<string, int>} */
    public function plan(ResearchExperiment $experiment, string $scope = 'primary', bool $allowUnavailableEvidence = false): array
    {
        if (! in_array($scope, ['primary', 'diagnostic'], true)
            || ! in_array($experiment->status, ['completed', 'partially_completed', 'failed', 'interrupted'], true)) {
            throw new InvalidArgumentException('AI evaluation requires a stopped experiment and a primary or diagnostic scope.');
        }
        $questions = $this->input->questions($experiment, $allowUnavailableEvidence);
        $rows = ThesisExperimentAttempt::query()->where('project_id', $experiment->project_id)
            ->where('experiment_key', $experiment->experiment_identity)->orderBy('id')
            ->get(['id', 'question_id', 'requested_model', 'method', 'repetition_index', 'status']);
        $first = $rows->first();
        $protocol = $first === null ? null : ThesisExperimentAttempt::query()->findOrFail($first->id)->details()['inference']['protocol_configuration'];
        if ($first !== null && hash('sha256', json_encode($protocol, JSON_THROW_ON_ERROR)) !== $experiment->configuration_identity) {
            throw new InvalidArgumentException('Saved inference protocol differs from the prepared experiment.');
        }
        $counts = ['successful' => 0, 'incomplete' => 0, 'failed' => 0, 'missing' => 0];
        $selected = [];
        $groups = $rows->groupBy(fn ($attempt): string => json_encode([$attempt->question_id, $attempt->requested_model,
            $attempt->method, $attempt->repetition_index], JSON_THROW_ON_ERROR));
        foreach ($groups as $history) {
            // Same canonical rule as ExportResults: earliest success, otherwise latest observation.
            $attempt = $history->firstWhere('status', 'successful') ?? $history->last();
            if (! isset($questions[$attempt->question_id]) || ! in_array($attempt->requested_model, $protocol['models'], true)
                || ! in_array($attempt->method, $protocol['methods'], true)
                || $attempt->repetition_index < 1 || $attempt->repetition_index > $experiment->repetitions
                || ! array_key_exists($attempt->status, $counts)) {
                throw new InvalidArgumentException('An attempt does not belong to the frozen experimental matrix.');
            }
            $counts[$attempt->status]++;
            if ($attempt->status === ($scope === 'primary' ? 'successful' : 'incomplete')) {
                $selected[] = (int) $attempt->id;
            }
        }
        $counts['missing'] = max(0, $experiment->total_cases - $groups->count());
        sort($selected);

        return ['attempts' => $selected, 'counts' => $counts];
    }

    public function start(ResearchExperiment $experiment, int $userId, bool $externalOptIn = false, string $scope = 'primary',
        ?string $expectedConfigurationHash = null): AiEvaluationRun
    {
        $config = $this->judge->configuration();
        if (! Schema::hasTable('ai_evaluation_runs')) {
            throw new InvalidArgumentException('Apply the AI evaluation database migration before starting.');
        }
        $horizonTimeout = (int) config('horizon.environments.'.app()->environment().'.supervisor-ai-evaluation.timeout',
            config('horizon.defaults.supervisor-ai-evaluation.timeout'));
        if ($horizonTimeout <= GradeResearchAnswerJob::TIMEOUT || (int) config('queue.connections.redis.retry_after') <= $horizonTimeout) {
            throw new InvalidArgumentException('AI grading requires job timeout < Horizon timeout < Redis retry_after.');
        }
        $cacheName = config('services.ollama.lock_store') ?: config('cache.default');
        if ((app()->isProduction() && in_array($cacheName, ['array', 'null'], true))
            || ! Cache::store($cacheName)->getStore() instanceof LockProvider) {
            throw new InvalidArgumentException('AI grading requires shared atomic locks in production.');
        }
        if ($expectedConfigurationHash !== null && ! hash_equals(hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)), $expectedConfigurationHash)) {
            throw new InvalidArgumentException('Judge configuration changed. Reload and review the destination before starting.');
        }
        if ($config['external'] && ! $externalOptIn) {
            throw new InvalidArgumentException('Explicit opt-in is required before sending experiment content to an external judge.');
        }
        $plan = $this->plan($experiment, $scope);
        if ($plan['attempts'] === []) {
            throw new InvalidArgumentException('No eligible saved answers exist for this assessment scope.');
        }
        $hash = hash('sha256', json_encode([$config, $scope, $experiment->dataset_sha256, $plan['attempts']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($experiment, $userId, $externalOptIn, $scope, $config, $plan, $hash): AiEvaluationRun {
            $locked = ResearchExperiment::query()->lockForUpdate()->findOrFail($experiment->id);
            if ($locked->status !== $experiment->status || $locked->experiment_identity !== $experiment->experiment_identity) {
                throw new InvalidArgumentException('The experiment changed while preparing evaluation.');
            }
            $existing = AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)->where('configuration_hash', $hash)->first();
            if ($existing !== null) {
                return $existing;
            }
            $run = AiEvaluationRun::forceCreate(['research_experiment_id' => $experiment->id, 'requested_by' => $userId,
                'scope' => $scope, 'status' => 'running', 'execution_identity' => (string) Str::uuid(),
                'configuration_hash' => $hash, 'configuration' => [...$config, 'case_counts' => $plan['counts']],
                'external_opt_in_at' => $config['external'] && $externalOptIn ? now() : null]);
            foreach (ThesisExperimentAttempt::query()->whereIn('id', $plan['attempts'])->orderBy('id')->lazyById(50) as $attempt) {
                $item = AiEvaluation::forceCreate(['ai_evaluation_run_id' => $run->id,
                    'thesis_experiment_attempt_id' => $attempt->id, 'blind_id' => $this->manual->identifier($attempt),
                    'rubric_version' => ManualEvaluation::RUBRIC]);
                GradeResearchAnswerJob::dispatch($item->id, $run->execution_identity)->afterCommit();
            }

            return $run;
        });
    }

    public function startAssisted(ResearchExperiment $experiment, int $userId, string $evaluator): AiEvaluationRun
    {
        $evaluator = trim($evaluator);
        if ($evaluator === '' || mb_strlen($evaluator) > 128 || ! Schema::hasTable('ai_evaluations')) {
            throw new InvalidArgumentException('AI evaluation tables and an explicitly entered evaluator name are required.');
        }
        $plan = $this->plan($experiment, allowUnavailableEvidence: true);
        if ($plan['attempts'] === []) {
            throw new InvalidArgumentException('No canonical successful answers are available.');
        }
        $config = ['origin' => 'AI-assisted', 'provider' => 'external-browser', 'evaluator' => $evaluator,
            'rubric_version' => ManualEvaluation::RUBRIC, 'dataset_sha256' => $experiment->dataset_sha256];
        $hash = hash('sha256', json_encode([$config, $plan['attempts']], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($experiment, $userId, $plan, $config, $hash): AiEvaluationRun {
            $locked = ResearchExperiment::query()->lockForUpdate()->findOrFail($experiment->id);
            if ($locked->status !== $experiment->status || $locked->experiment_identity !== $experiment->experiment_identity) {
                throw new InvalidArgumentException('Experiment changed while preparing evaluation.');
            }
            $existing = AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)->where('configuration_hash', $hash)->first();
            if ($existing !== null) {
                return $existing;
            }
            $run = AiEvaluationRun::forceCreate(['research_experiment_id' => $experiment->id, 'requested_by' => $userId,
                'scope' => 'primary', 'status' => 'awaiting_input', 'execution_identity' => (string) Str::uuid(),
                'configuration_hash' => $hash, 'configuration' => $config]);
            $blindIds = [];
            foreach (ThesisExperimentAttempt::query()->whereIn('id', $plan['attempts'])->orderBy('id')->get(['id', 'attempt_id']) as $attempt) {
                $blindId = $this->manual->identifier($attempt);
                $blindIds[] = $blindId;
                AiEvaluation::forceCreate(['ai_evaluation_run_id' => $run->id, 'thesis_experiment_attempt_id' => $attempt->id,
                    'blind_id' => $blindId, 'rubric_version' => ManualEvaluation::RUBRIC]);
            }
            sort($blindIds, SORT_STRING);
            $run->forceFill(['configuration' => [...$config, 'pilot_ids' => array_slice($blindIds, 0, 5)]])->save();

            return $run;
        });
    }

    /** @param array<string, mixed> $grade Returns false for an identical repeated submission. */
    public function saveAssisted(AiEvaluationRun $run, AiEvaluation $item, int $userId, array $grade): bool
    {
        return DB::transaction(function () use ($run, $item, $userId, $grade): bool {
            $current = AiEvaluationRun::query()->lockForUpdate()->findOrFail($run->id);
            $item = AiEvaluation::query()->lockForUpdate()->findOrFail($item->id);
            $config = $current->configuration;
            if (($config['origin'] ?? null) !== 'AI-assisted' || $item->ai_evaluation_run_id !== $current->id
                || $grade['evaluator'] !== $config['evaluator'] || $grade['rubric_version'] !== $item->rubric_version) {
                throw new InvalidArgumentException('Evaluator, rubric or campaign does not match.');
            }
            $plan = $this->plan($current->experiment, allowUnavailableEvidence: true);
            if (! in_array($item->thesis_experiment_attempt_id, $plan['attempts'], true)) {
                throw new InvalidArgumentException('This answer is no longer eligible.');
            }
            $input = $this->input->prepare($current->experiment, $item->attempt, 'primary', allowUnavailableEvidence: true);
            if ($grade['answer_id'] !== $input['answer_id'] || ! is_array($grade['fact_coverage'])
                || ! array_is_list($grade['fact_coverage']) || count($grade['fact_coverage']) !== count($input['required_facts'])
                || array_filter($grade['fact_coverage'], fn ($v): bool => ! is_bool($v)) !== []
                || ! in_array($grade['score'], [0, 1, 2], true) || trim($grade['rationale']) === ''
                || ($grade['needs_human_review'] && trim($grade['review_reason']) === '')) {
                throw new InvalidArgumentException('Provide a score, rationale, every fact decision and the review reason when flagged.');
            }
            $saved = ['origin' => 'AI-assisted', 'evaluator' => $config['evaluator'], 'rubric_version' => $item->rubric_version,
                'answer_id' => $input['answer_id'], 'score' => $grade['score'], 'fact_coverage' => $grade['fact_coverage'],
                'rationale' => $grade['rationale'], 'needs_human_review' => $grade['needs_human_review'],
                'review_reason' => $grade['review_reason'], 'phase' => in_array($item->blind_id, $config['pilot_ids'], true) ? 'pilot' : 'main'];
            if ($item->status === 'completed') {
                if (($item->payload['assisted_grade'] ?? null) !== $saved) {
                    throw new InvalidArgumentException('A conflicting AI-assisted grade exists; it was not overwritten.');
                }

                return false;
            }
            $item->forceFill(['status' => 'completed', 'score' => $grade['score'],
                'needs_human_review' => $grade['needs_human_review'], 'evaluated_at' => now(),
                'payload' => ['input' => $input, 'assisted_grade' => $saved, 'entered_by' => $userId]])->save();
            if (! $current->evaluations()->where('status', '!=', 'completed')->exists()) {
                $current->forceFill(['status' => 'completed', 'finished_at' => now()])->save();
            }

            return true;
        });
    }

    public function pause(AiEvaluationRun $run): void
    {
        AiEvaluationRun::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'paused']);
    }

    public function resume(AiEvaluationRun $run): void
    {
        if (($run->configuration['origin'] ?? null) === 'AI-assisted') {
            throw new InvalidArgumentException('Continue browser entry using the unevaluated filter.');
        }
        DB::transaction(function () use ($run): void {
            $current = AiEvaluationRun::query()->lockForUpdate()->findOrFail($run->id);
            $stale = now()->subSeconds(GradeResearchAnswerJob::TIMEOUT + 60);
            if ($current->evaluations()->where('status', 'running')->where('claimed_at', '>', $stale)->exists()) {
                throw new InvalidArgumentException('Wait for the in-flight evaluation to finish before resuming.');
            }
            $current->evaluations()->whereIn('status', ['failed', 'running'])->update([
                'status' => 'pending', 'claim_token' => null, 'claimed_at' => null, 'round_attempts' => 0, 'safe_error' => null]);
            $pending = $current->evaluations()->where('status', 'pending')->pluck('id');
            if ($pending->isNotEmpty() && $current->sample !== null) {
                throw new InvalidArgumentException('A validation sample is already frozen. Use a new judge configuration for a new grading campaign.');
            }
            $current->forceFill(['status' => $pending->isEmpty() ? 'completed' : 'running',
                'execution_identity' => (string) Str::uuid(), 'finished_at' => $pending->isEmpty() ? now() : null])->save();
            foreach ($pending as $id) {
                GradeResearchAnswerJob::dispatch((int) $id, $current->execution_identity)->afterCommit();
            }
        });
    }

    /** Returns a retry delay without counting queue/rate-limit waits as judge requests. */
    public function process(int $id, string $execution, string $token): ?int
    {
        $started = microtime(true);
        $item = AiEvaluation::query()->findOrFail($id);
        $run = $item->run;
        if (($run->configuration['origin'] ?? null) === 'AI-assisted') {
            return null;
        }
        if ($run->execution_identity !== $execution || $run->status !== 'running' || $item->status === 'completed' || $item->status === 'failed') {
            return null;
        }
        $config = $run->configuration;
        $store = Cache::store(config('services.ollama.lock_store') ?: config('cache.default'))->getStore();
        if (! $store instanceof LockProvider) {
            throw new InvalidArgumentException('AI grading requires a shared cache with atomic lock support.');
        }
        $lock = null;
        for ($slot = 0; $slot < $config['concurrency']; $slot++) {
            $candidate = $store->lock('codeatlas:ai-judge:slot:'.$slot, GradeResearchAnswerJob::TIMEOUT + 60);
            if ($candidate->get()) {
                $lock = $candidate;
                break;
            }
        }
        if ($lock === null) {
            return 10;
        }
        $ollamaLock = $config['provider'] === 'ollama' ? $store->lock('codeatlas:ollama-inference', GradeResearchAnswerJob::TIMEOUT + 60) : null;
        try {
            if ($ollamaLock !== null && ! $ollamaLock->get()) {
                return 10;
            }
            $rateKey = 'ai-judge:'.hash('sha256', $config['provider'].':'.$config['url']);
            if (! RateLimiter::attempt($rateKey, $config['requests_per_minute'], fn (): bool => true, 60)) {
                return max(1, RateLimiter::availableIn($rateKey));
            }
            $claimed = DB::transaction(function () use ($id, $execution, $token): int {
                $item = AiEvaluation::query()->findOrFail($id);
                $run = AiEvaluationRun::query()->lockForUpdate()->findOrFail($item->ai_evaluation_run_id);
                $item = AiEvaluation::query()->lockForUpdate()->findOrFail($id);
                if ($run->execution_identity !== $execution || $run->status !== 'running'
                    || ! in_array($item->status, ['pending', 'running'], true)
                    || ($item->status === 'running' && $item->claimed_at?->gt(now()->subSeconds(GradeResearchAnswerJob::TIMEOUT + 60)))) {
                    return 0;
                }
                $exhausted = $item->round_attempts >= $run->configuration['max_attempts'];
                $item->forceFill(['status' => 'running', 'claim_token' => $token, 'claimed_at' => now(),
                    'judge_attempts' => $item->judge_attempts + ($exhausted ? 0 : 1),
                    'round_attempts' => $item->round_attempts + ($exhausted ? 0 : 1), 'safe_error' => null])->save();

                return $exhausted ? 2 : 1;
            });
            if ($claimed === 0) {
                return null;
            }
            if ($claimed === 2) {
                return $this->finish($id, $execution, $token, ['error' => 'judge_retry_budget_exhausted', 'submission_attempted' => false]);
            }
            try {
                $input = $this->input->prepare($run->experiment, $item->attempt, $run->scope);
                $details = $item->attempt->details();
                $category = $details['dataset_question']['category'];
                AiEvaluation::query()->whereKey($id)->where('claim_token', $token)->firstOrFail()
                    ->forceFill(['payload' => [...($item->payload ?? []), 'input' => $input, 'category' => $category,
                        'inference_recovery' => isset($details['execution']['recovery'])]])->save();
                if (microtime(true) - $started + $config['timeout'] + 60 >= GradeResearchAnswerJob::TIMEOUT) {
                    throw new AiJudgeException('judge_time_budget_exhausted');
                }
                $observation = $this->judge->grade($config, $input, $run->external_opt_in_at !== null);

                return $this->finish($id, $execution, $token, $observation);
            } catch (AiJudgeException $error) {
                return $this->finish($id, $execution, $token, ['submission_attempted' => false,
                    ...$error->observation, 'error' => $error->getMessage()], $error->retryable);
            } catch (InvalidArgumentException) {
                return $this->finish($id, $execution, $token, ['error' => 'frozen_input_unavailable', 'submission_attempted' => false]);
            } catch (Throwable $error) {
                $this->finish($id, $execution, $token, ['error' => 'judge_job_failed']);
                throw $error;
            }
        } finally {
            $ollamaLock?->release();
            $lock->release();
        }
    }

    public function interrupted(int $id, string $execution, string $token): void
    {
        DB::transaction(function () use ($id, $execution, $token): void {
            $item = AiEvaluation::query()->findOrFail($id);
            $run = AiEvaluationRun::query()->lockForUpdate()->findOrFail($item->ai_evaluation_run_id);
            $item = AiEvaluation::query()->lockForUpdate()->findOrFail($id);
            if ($run->execution_identity !== $execution || ! in_array($item->status, ['pending', 'running'], true)
                || ($item->status === 'running' && $item->claim_token !== $token)) {
                return;
            }
            $unclaimed = $item->status === 'pending';
            if ($unclaimed) {
                $item->forceFill(['status' => 'running', 'claim_token' => $token])->save();
            }
            $this->finish($id, $execution, $token, ['error' => 'judge_worker_interrupted',
                'submission_attempted' => $unclaimed ? false : null]);
        });
    }

    /** @param array<string, mixed> $observation */
    public function finish(int $id, string $execution, string $token, #[\SensitiveParameter] array $observation, bool $retryable = false): ?int
    {
        return DB::transaction(function () use ($id, $execution, $token, $observation, $retryable): ?int {
            $item = AiEvaluation::query()->findOrFail($id);
            $run = AiEvaluationRun::query()->lockForUpdate()->findOrFail($item->ai_evaluation_run_id);
            $item = AiEvaluation::query()->lockForUpdate()->findOrFail($id);
            if ($run->execution_identity !== $execution || $item->claim_token !== $token || $item->status !== 'running') {
                return null;
            }
            if (isset($observation['result'])) {
                if ($run->provider_identity !== null && $run->provider_identity !== $observation['identity']) {
                    $observation['error'] = 'judge_model_version_changed';
                    unset($observation['result']);
                } elseif ($run->provider_identity === null) {
                    $run->forceFill(['provider_identity' => $observation['identity']])->save();
                }
            }
            $retry = isset($observation['error']) && $retryable && $item->round_attempts < $run->configuration['max_attempts'];
            $payload = $item->payload ?? [];
            $payload['history'][] = [...$observation, 'finished_at' => now()->toIso8601String()];
            $result = $observation['result'] ?? null;
            if ($result !== null) {
                $payload['result'] = $result;
            }
            $item->forceFill(['status' => $result !== null ? 'completed' : ($retry ? 'pending' : 'failed'),
                'score' => $result['score'] ?? null, 'needs_human_review' => $result['needs_human_review'] ?? true,
                'safe_error' => $observation['error'] ?? null, 'payload' => $payload,
                'prompt_hash' => $observation['prompt_hash'] ?? $item->prompt_hash,
                'claim_token' => null, 'claimed_at' => null, 'evaluated_at' => $result === null ? null : now()])->save();
            if ($run->status === 'running' && ! $run->evaluations()->whereIn('status', ['pending', 'running'])->exists()) {
                $run->forceFill(['status' => $run->evaluations()->where('status', 'failed')->exists() ? 'completed_with_failures' : 'completed',
                    'finished_at' => now()])->save();
            }

            return $retry ? min(300, 15 * (2 ** ($item->round_attempts - 1))) : null;
        });
    }

    /** @param array<array-key, mixed> $coverage */
    public function review(AiEvaluationRun $run, AiEvaluation $item, int $userId, string $decision,
        ?int $score = null, array $coverage = [], string $notes = ''): void
    {
        DB::transaction(function () use ($run, $item, $userId, $decision, $score, $coverage, $notes): void {
            $current = AiEvaluation::query()->lockForUpdate()->findOrFail($item->id);
            if ($current->ai_evaluation_run_id !== $run->id || $current->status !== 'completed'
                || ! in_array($decision, ['accept', 'correct', 'uncertain'], true)) {
                throw new InvalidArgumentException('This AI grade is not open for review.');
            }
            $payload = $current->payload;
            $aiCoverage = $payload['assisted_grade']['fact_coverage'] ?? array_map(
                fn ($i): bool => in_array($i, $payload['result']['required_facts_satisfied'] ?? [], true),
                array_keys($payload['input']['required_facts']));
            if ($decision === 'accept') {
                $score = $current->score;
                $coverage = $aiCoverage;
            } elseif ($decision === 'uncertain') {
                $score = null;
                $coverage = [];
            } elseif (! in_array($score, [0, 1, 2], true) || count($coverage) !== count($payload['input']['required_facts'])
                || ! array_is_list($coverage) || array_filter($coverage, fn ($v): bool => ! is_bool($v)) !== []) {
                throw new InvalidArgumentException('A correction requires a rubric score and one decision per required fact.');
            }
            if (mb_strlen($notes) > 8000) {
                throw new InvalidArgumentException('Review notes are too long.');
            }
            if ($decision === 'correct' && trim($notes) === '') {
                throw new InvalidArgumentException('A correction requires a comment explaining the human decision.');
            }
            $data = ['status' => $score === null ? 'needs_human_review' : 'human_validated',
                'fact_coverage' => $coverage, 'notes' => $notes,
                'score_disagreement' => $score !== null && $score !== $current->score,
                'fact_disagreement' => $score !== null && $coverage !== $aiCoverage];
            $previous = $current->reviews()->latest('id')->first();
            if ($previous !== null && $previous->reviewer_id === $userId && $previous->decision === $decision
                && $previous->score === $score && $previous->payload === $data) {
                return;
            }
            AiEvaluationReview::forceCreate(['ai_evaluation_id' => $current->id, 'reviewer_id' => $userId,
                'decision' => $decision, 'score' => $score, 'payload' => $data]);
        });
    }
}
