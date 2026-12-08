<?php

namespace App\Research;

use App\Jobs\GradeResearchAnswerJob;
use App\Models\AiEvaluation;
use App\Models\AiEvaluationReview;
use App\Models\AiEvaluationRun;
use App\Models\ResearchExperiment;
use App\Models\ThesisAnswerEvaluation;
use App\Models\ThesisExperimentAttempt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AiEvaluationReport
{
    public function __construct(private readonly ManualEvaluation $manual, private readonly ResearchFiles $files) {}

    /** @return array<string, mixed> */
    public function assistedPreview(ResearchExperiment $experiment, AiEvaluationWorkflow $workflow, AiEvaluationInput $input, int $page): array
    {
        $plan = $workflow->plan($experiment, allowUnavailableEvidence: true);
        $attempts = ThesisExperimentAttempt::query()->whereIn('id', $plan['attempts'])->get(['id', 'attempt_id'])
            ->sortBy(fn ($attempt): string => $this->manual->identifier($attempt))->values();
        $total = $attempts->count();
        $page = max(1, min($page, max(1, $total)));
        $attempt = $attempts->get($page - 1);
        $items = [];
        if ($attempt !== null) {
            $prepared = $input->prepare($experiment, ThesisExperimentAttempt::query()->findOrFail($attempt->id), 'primary', allowUnavailableEvidence: true);
            $items[] = ['id' => $page, 'case_identifier' => $prepared['case_identifier'], 'answer_id' => $prepared['answer_id'],
                'phase' => $page <= 5 ? 'pilot' : 'main', 'status' => 'preview', 'evaluated_at' => null,
                'human_validated' => false, 'input' => $prepared, 'grade' => null];
        }

        return ['items' => $items, 'page' => $page, 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function assistedData(AiEvaluationRun $run, AiEvaluationInput $input, int $page = 1, string $filter = 'pending', bool $export = false): array
    {
        $config = $run->configuration;
        if (($config['origin'] ?? null) !== 'AI-assisted') {
            throw new InvalidArgumentException('This campaign is not a browser AI-assisted evaluation.');
        }
        $summary = $this->assistedReviewSummary($run);
        $query = $run->evaluations()->with(['reviews' => fn ($query) => $query->orderBy('id'), 'reviews.reviewer:id,name'])->orderBy('blind_id');
        if ($filter === 'pending') {
            $query->where('status', 'pending');
        } elseif ($filter === 'pilot') {
            $query->whereIn('blind_id', $config['pilot_ids']);
        } elseif ($filter === 'completed') {
            $query->where('status', 'completed');
        } elseif ($filter === 'review') {
            $query->whereIn('id', $summary['needs_review_ids']);
        } elseif ($filter === 'reviewed') {
            $query->whereIn('id', $summary['reviewed_ids']);
        } elseif ($filter === 'sample') {
            $query->whereIn('id', $summary['sample']['ids']);
        }
        if ($export) {
            $query->where('status', 'completed');
        }
        $total = (clone $query)->count();
        $page = max(1, min($page, max(1, $total)));
        $items = [];
        foreach (($export ? $query->lazy(100) : $query->offset($page - 1)->limit(1)->get()) as $item) {
            $payload = $item->payload;
            // Export the immutable input saved with the grade; rebuilding every card rereads
            // large generation payloads and snapshot files, exceeding the HTTP timeout.
            $prepared = $item->status === 'completed' ? ($payload['input'] ?? null)
                : $input->prepare($run->experiment, $item->attempt, 'primary', allowUnavailableEvidence: true);
            if (! is_array($prepared) || ! is_string($prepared['answer_id'] ?? null)) {
                throw new InvalidArgumentException('Saved evaluation input is unavailable.');
            }
            $latest = $item->reviews->last();
            $items[] = ['id' => $item->id, 'case_identifier' => $item->blind_id,
                'answer_id' => $prepared['answer_id'], 'status' => $item->status,
                'phase' => in_array($item->blind_id, $config['pilot_ids'], true) ? 'pilot' : 'main',
                'input' => $prepared, 'grade' => $payload['assisted_grade'] ?? null,
                'evaluated_at' => $item->evaluated_at, 'human_validated' => $latest !== null && $latest->score !== null,
                'sampled' => in_array($item->id, $summary['sample']['ids'], true),
                'latest_review' => $latest === null ? null : $this->reviewData($latest),
                ...($export ? ['human_review_history' => $item->reviews->map(fn ($review): array => $this->reviewData($review))->all()] : [])];
        }
        $completed = $run->evaluations()->where('status', 'completed')->count();

        return ['run' => ['id' => $run->id, 'origin' => $config['origin'], 'evaluator' => $config['evaluator'],
            'rubric_version' => $config['rubric_version'], 'status' => $run->status],
            'counts' => ['total' => $run->evaluations()->count(), 'completed' => $completed,
                'pilot_total' => count($config['pilot_ids']),
                'pilot_saved' => $run->evaluations()->whereIn('blind_id', $config['pilot_ids'])->where('status', 'completed')->count()],
            'human_review' => array_diff_key($summary, ['needs_review_ids' => true, 'reviewed_ids' => true]),
            'items' => $items, 'pagination' => ['page' => $page, 'pages' => max(1, $total), 'total' => $total, 'filter' => $filter]];
    }

    /** @return array<string, mixed> */
    private function reviewData(AiEvaluationReview $review): array
    {
        return ['id' => $review->id, 'decision' => $review->decision, 'score' => $review->score,
            'status' => $review->score === null ? 'needs_human_review' : 'human_validated',
            'reviewer_id' => $review->reviewer_id, 'reviewer' => $review->reviewer?->name,
            'created_at' => $review->created_at, 'payload' => $review->payload];
    }

    /** @return array<string, mixed> */
    private function assistedReviewSummary(AiEvaluationRun $run): array
    {
        $items = $run->evaluations()->where('status', 'completed')->with(['reviews' => fn ($query) => $query->orderBy('id')])
            ->get(['id', 'blind_id', 'score', 'needs_human_review']);
        // A stable additional sample never changes campaign configuration or the AI's original flags.
        $sampleIds = $items->where('needs_human_review', false)
            ->sortBy(fn ($item): string => hash('sha256', 'human-validation-v1:42:'.$run->id.':'.$item->blind_id))
            ->take(20)->pluck('id')->all();
        $reviewedIds = $needsReviewIds = $pairs = $samplePairs = [];
        $flaggedReviewed = 0;
        foreach ($items as $item) {
            $review = $item->reviews->last();
            if ($review === null || $review->score === null) {
                if ($item->needs_human_review || $review?->decision === 'uncertain') {
                    $needsReviewIds[] = $item->id;
                }

                continue;
            }
            $reviewedIds[] = $item->id;
            $flaggedReviewed += $item->needs_human_review ? 1 : 0;
            $pair = ['ai' => $item->score, 'human' => $review->score, 'ai_facts' => [], 'human_facts' => []];
            $pairs[] = $pair;
            if (in_array($item->id, $sampleIds, true)) {
                $samplePairs[] = $pair;
            }
        }
        $flagged = $items->where('needs_human_review', true)->count();

        return ['completed' => $items->count(), 'reviewed' => count($reviewedIds), 'remaining' => $items->count() - count($reviewedIds),
            'flagged_total' => $flagged, 'flagged_reviewed' => $flaggedReviewed, 'flagged_remaining' => $flagged - $flaggedReviewed,
            'needs_human_review' => count($needsReviewIds), 'needs_review_ids' => $needsReviewIds, 'reviewed_ids' => $reviewedIds,
            'sample' => ['version' => 'human-validation-v1', 'seed' => 42, 'ids' => $sampleIds,
                'size' => count($sampleIds), 'reviewed' => count($samplePairs), 'remaining' => count($sampleIds) - count($samplePairs)],
            'agreement_all_reviewed' => $this->agreement($pairs), 'agreement_validation_sample' => $this->agreement($samplePairs),
            'sampling_note' => 'Additional deterministic sample of up to 20 unflagged answers, seed 42. Agreement is descriptive for reviewed cases, not population accuracy. Accepted grades are AI-assisted human validations.'];
    }

    /** @return array<string, mixed> */
    public function assistedAnalysisExport(AiEvaluationRun $run, AiEvaluationInput $input, string $filter = 'completed'): array
    {
        $data = $this->assistedData($run, $input, filter: $filter, export: true);
        $experiment = $run->experiment;
        $questions = $input->questions($experiment, allowUnavailableEvidence: true);
        $attempts = ThesisExperimentAttempt::query()->where('project_id', $experiment->project_id)
            ->where('experiment_key', $experiment->experiment_identity)->orderBy('id')->get([
                'id', 'attempt_id', 'case_key', 'question_id', 'requested_model', 'returned_model', 'method',
                'repetition_index', 'status', 'project_revision_id', 'revision_fingerprint', 'dataset_sha256', 'created_at',
            ]);
        $byId = $attempts->keyBy('id');
        $gradedAttempts = $run->evaluations()->pluck('thesis_experiment_attempt_id', 'id');
        // Use the same logical case and earliest-success rule as the runner and existing reports.
        // Joining histories or reviews as rows would multiply the number of evaluated answers.
        $groups = $attempts->groupBy(fn ($a): string => json_encode([$a->question_id, $a->requested_model, $a->method, $a->repetition_index], JSON_THROW_ON_ERROR));
        $historyIds = [];
        $histories = [];
        $canonical = [];
        foreach ($groups as $history) {
            $answer = $history->firstWhere('status', 'successful');
            if ($answer !== null) {
                $canonical[$answer->attempt_id] = $answer;
                foreach ($history as $attempt) {
                    $historyIds[$attempt->id] = $answer->attempt_id;
                }
            }
        }
        $exported = array_fill_keys(array_column($data['items'], 'answer_id'), true);
        $historyIds = array_filter($historyIds, fn ($id): bool => isset($exported[$id]));
        $protocol = null;
        // Only one large encrypted generation payload is resident at a time. Keep just
        // recorded metrics and failure/recovery details, never prompts or retrieval context.
        foreach (ThesisExperimentAttempt::query()->whereIn('id', array_keys($historyIds))->select(['id', 'payload'])->lazyById(1) as $stored) {
            $attempt = $byId[$stored->id];
            $details = $stored->details();
            $protocol ??= $details['inference']['protocol_configuration'] ?? null;
            $histories[$historyIds[$stored->id]][] = ['attempt_id' => $attempt->id, 'answer_id' => $attempt->attempt_id,
                'experimental_case_id' => $attempt->case_key, 'status' => $attempt->status, 'created_at' => $attempt->created_at,
                'is_canonical' => $attempt->attempt_id === $historyIds[$stored->id],
                'generation' => $this->generationMetrics($details, $byId)];
            unset($details);
        }
        $seen = [];
        $combinations = [];
        foreach ($data['items'] as &$row) {
            $attempt = $canonical[$row['answer_id']] ?? null;
            $question = $attempt === null ? null : ($questions[$attempt->question_id] ?? null);
            if ($attempt === null || $question === null || isset($seen[$row['answer_id']])
                || $gradedAttempts->get($row['id']) !== $attempt->id
                || $row['case_identifier'] !== $this->manual->identifier($attempt)
                || ($row['grade']['answer_id'] ?? null) !== $attempt->attempt_id
                || $attempt->dataset_sha256 !== $experiment->dataset_sha256
                || $attempt->project_revision_id !== $question['revision_id']
                || $attempt->revision_fingerprint !== $question['revision_fingerprint']) {
                throw new InvalidArgumentException('Export contains a duplicate or a grade without an exact canonical answer match.');
            }
            $seen[$row['answer_id']] = true;
            $history = $histories[$row['answer_id']];
            $generation = collect($history)->firstWhere('is_canonical', true)['generation'];
            $row['analysis'] = ['canonical_attempt_id' => $attempt->id, 'canonical_answer_id' => $attempt->attempt_id,
                'experimental_case_id' => $attempt->case_key, 'question_id' => $attempt->question_id,
                'question_category' => $question['category'], 'difficulty' => $question['difficulty'] ?? null,
                'model' => $attempt->requested_model, 'returned_model' => $attempt->returned_model,
                'retrieval' => $attempt->method, 'repetition_index' => $attempt->repetition_index,
                'canonical_status' => $attempt->status, 'generation' => $generation,
                'attempt_count' => count($history), 'retry_count' => max(0, count($history) - 1), 'attempt_history' => $history];
            $coverage = $row['grade']['fact_coverage'];
            $row['coverage'] = ['facts_total' => count($coverage), 'facts_covered' => count(array_filter($coverage)),
                'ratio' => $coverage === [] ? null : count(array_filter($coverage)) / count($coverage)];
            $key = json_encode([$attempt->requested_model, $attempt->method], JSON_THROW_ON_ERROR);
            $combinations[$key] ??= ['model' => $attempt->requested_model, 'retrieval' => $attempt->method, 'answers' => 0, 'question_ids' => []];
            $combinations[$key]['answers']++;
            $combinations[$key]['question_ids'][$attempt->question_id] = true;
        }
        unset($row);
        $matrix = [];
        foreach ($protocol['models'] ?? [] as $model) {
            foreach ($protocol['methods'] ?? [] as $method) {
                $key = json_encode([$model, $method], JSON_THROW_ON_ERROR);
                $group = $combinations[$key] ?? ['model' => $model, 'retrieval' => $method, 'answers' => 0, 'question_ids' => []];
                $matrix[] = ['model' => $model, 'retrieval' => $method, 'answers' => $group['answers'],
                    'unique_questions' => count($group['question_ids']),
                    'complete' => $group['answers'] === count($questions) * $experiment->repetitions && count($group['question_ids']) === count($questions)];
            }
        }

        return [...$data, 'export' => ['blinded' => false, 'input_source' => 'Immutable input saved at evaluation time; snapshot files are not reread.',
            'project_id' => $experiment->project_id, 'experiment_id' => $experiment->id, 'experiment_identity' => $experiment->experiment_identity,
            'dataset_record_id' => $experiment->research_dataset_id, 'dataset_id' => $experiment->dataset->dataset_id,
            'dataset_version' => $experiment->dataset->dataset_version, 'dataset_sha256' => $experiment->dataset_sha256,
            'generation_metrics_source' => 'Recorded thesis_experiment_attempts.payload.inference; no remeasurement or estimates.',
            'evaluator_metrics' => ['input_tokens' => null, 'output_tokens' => null, 'duration_ms' => null,
                'availability' => 'Not recorded for the external browser evaluator. Evaluation timestamps are not generation timings.'],
            'history_scope' => 'Persisted attempts for the exact experiment/question/model/retrieval/repetition. Unrecorded requests and queue-level retries cannot be reconstructed.',
            'missing_values' => 'JSON null and empty CSV cells mean unavailable. Missing generation fields are listed per attempt. Category is the frozen dataset label; difficulty is null if not separately recorded.'],
            'validation' => ['rows' => count($data['items']), 'unique_answers' => count($seen),
                'unique_cases' => count(array_unique(array_column($data['items'], 'case_identifier'))),
                'unique_experimental_cases' => count(array_unique(array_column(array_column($data['items'], 'analysis'), 'experimental_case_id'))),
                'expected_answers' => $experiment->total_cases, 'expected_questions' => count($questions),
                'duplicate_answers' => count($data['items']) - count($seen), 'combinations' => $matrix,
                'complete_matrix' => $matrix !== [] && count($seen) === $experiment->total_cases
                    && count($combinations) === count($matrix) && ! in_array(false, array_column($matrix, 'complete'), true)]];
    }

    /** @param array<string, mixed> $details
     * @param  Collection<int, ThesisExperimentAttempt>  $attempts
     * @return array<string, mixed>
     */
    private function generationMetrics(array $details, Collection $attempts): array
    {
        $inference = $details['inference'] ?? [];
        $metrics = $inference['actual_metrics'] ?? [];
        $recovery = $details['execution']['recovery'] ?? null;
        $result = ['actual_input_tokens' => $metrics['prompt_eval_count'] ?? null, 'actual_output_tokens' => $metrics['eval_count'] ?? null,
            'total_duration_ns' => $metrics['total_duration'] ?? null, 'load_duration_ns' => $metrics['load_duration'] ?? null,
            'prompt_eval_duration_ns' => $metrics['prompt_eval_duration'] ?? null, 'eval_duration_ns' => $metrics['eval_duration'] ?? null,
            'inference_wall_ms' => $inference['timings_ms']['inference_wall'] ?? null, 'end_to_end_ms' => $inference['timings_ms']['total_wall'] ?? null,
            'context_construction_ms' => $inference['timings_ms']['context_construction'] ?? null,
            'request_timeout_seconds' => $inference['request']['timeout_seconds'] ?? null,
            'completion_status' => $inference['completion']['status'] ?? null, 'stop_reason' => $inference['completion']['stop_reason'] ?? null,
            'submission_attempted' => $inference['submission_attempted'] ?? null,
            'recovery' => $recovery === null ? null : [...$recovery,
                'previous_answer_id' => $attempts->get($recovery['previous_attempt_id'] ?? null)?->attempt_id],
            'error' => $inference['error'] ?? null];
        $result['unavailable_fields'] = array_keys(array_filter(array_intersect_key($result, array_flip([
            'actual_input_tokens', 'actual_output_tokens', 'total_duration_ns', 'load_duration_ns', 'prompt_eval_duration_ns',
            'eval_duration_ns', 'inference_wall_ms', 'end_to_end_ms', 'context_construction_ms', 'request_timeout_seconds',
        ])), fn ($value): bool => $value === null));

        return $result;
    }

    /** @param array<string, mixed> $data */
    public function assistedAnalysisCsv(array $data): string
    {
        $rows = [];
        foreach ($data['items'] as $item) {
            $grade = $item['grade'];
            $analysis = $item['analysis'];
            $row = ['case_identifier' => $item['case_identifier'], 'answer_id' => $item['answer_id'],
                'origin' => $grade['origin'], 'evaluator' => $grade['evaluator'], 'rubric_version' => $grade['rubric_version'],
                'phase' => $item['phase'], 'score' => $grade['score'], 'fact_coverage' => $grade['fact_coverage'],
                'rationale' => $grade['rationale'], 'needs_human_review' => $grade['needs_human_review'],
                'review_reason' => $grade['review_reason'], 'evaluated_at' => $item['evaluated_at']?->toIso8601String(),
                'human_validated' => $item['human_validated'], 'human_score' => $item['latest_review']['score'] ?? null,
                'human_decision' => $item['latest_review']['decision'] ?? null, 'human_status' => $item['latest_review']['status'] ?? null,
                'human_reviewer_id' => $item['latest_review']['reviewer_id'] ?? null, 'human_reviewer' => $item['latest_review']['reviewer'] ?? null,
                'human_reviewed_at' => isset($item['latest_review']) ? $item['latest_review']['created_at']?->toIso8601String() : null,
                'human_comment' => $item['latest_review']['payload']['notes'] ?? null,
                'human_fact_coverage' => $item['latest_review']['payload']['fact_coverage'] ?? null,
                'human_review_history' => $item['human_review_history'], 'validation_sample' => $item['sampled'],
                'agreement_all_reviewed' => $data['human_review']['agreement_all_reviewed'],
                'agreement_validation_sample' => $data['human_review']['agreement_validation_sample'],
                'facts_total' => $item['coverage']['facts_total'],
                'facts_covered' => $item['coverage']['facts_covered'], 'coverage_ratio' => $item['coverage']['ratio'],
                'project_id' => $data['export']['project_id'], 'experiment_id' => $data['export']['experiment_id'],
                'ai_evaluation_run_id' => $data['run']['id'], 'ai_evaluation_id' => $item['id'],
                'dataset_record_id' => $data['export']['dataset_record_id'], 'dataset_id' => $data['export']['dataset_id'],
                'dataset_version' => $data['export']['dataset_version'], 'dataset_sha256' => $data['export']['dataset_sha256'],
                'revision_id' => $item['input']['revision_id'], 'revision_fingerprint' => $item['input']['revision_fingerprint'],
                ...array_diff_key($analysis, ['generation' => true, 'attempt_history' => true])];
            foreach ($analysis['generation'] as $key => $value) {
                $row['generation_'.$key] = $value;
            }
            $rows[] = [...$row, 'attempt_history' => $analysis['attempt_history'],
                'evaluator_input_tokens' => null, 'evaluator_output_tokens' => null, 'evaluator_duration_ms' => null];
        }

        return $this->files->csv($rows);
    }

    /** @return array<string, mixed> */
    public function runSummary(AiEvaluationRun $run): array
    {
        $config = $run->configuration;
        $counts = $run->evaluations()->select('status')->selectRaw('count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->all();
        if (($config['origin'] ?? null) === 'AI-assisted') {
            return ['id' => $run->id, 'status' => $run->status, 'origin' => $config['origin'],
                'evaluator' => $config['evaluator'], 'rubric_version' => $config['rubric_version'], 'counts' => $counts];
        }
        $inFlight = $run->evaluations()->where('status', 'running')
            ->where('claimed_at', '>', now()->subSeconds(GradeResearchAnswerJob::TIMEOUT + 60))->count();

        return ['id' => $run->id, 'scope' => $run->scope, 'status' => $run->status,
            'provider' => $config['provider'], 'model' => $config['model'], 'url' => $config['url'],
            'configuration_hash' => $run->configuration_hash, 'prompt_version' => $config['prompt_version'],
            'rubric_version' => $config['rubric_version'], 'timeout' => $config['timeout'],
            'max_output_tokens' => $config['max_output_tokens'], 'concurrency' => $config['concurrency'],
            'requests_per_minute' => $config['requests_per_minute'], 'max_attempts' => $config['max_attempts'],
            'provider_identity' => $run->provider_identity, 'external_opt_in_at' => $run->external_opt_in_at,
            'created_at' => $run->created_at, 'finished_at' => $run->finished_at,
            'counts' => ['total' => array_sum($counts), ...array_replace(['pending' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0], $counts)],
            'in_flight' => $inFlight, 'stale_running' => max(0, ($counts['running'] ?? 0) - $inFlight),
            'case_counts' => $config['case_counts'], 'sample' => $run->sample === null ? null : array_diff_key($run->sample, ['ids' => true])];
    }

    /** @return Collection<int, AiEvaluation> */
    private function items(AiEvaluationRun $run): Collection
    {
        return $run->evaluations()->with(['attempt:id,requested_model,method', 'reviews' => fn ($query) => $query->orderBy('id')])->orderBy('id')->get();
    }

    public function sample(AiEvaluationRun $run, int $size, int $seed = 42): void
    {
        if (($run->configuration['origin'] ?? null) === 'AI-assisted') {
            throw new InvalidArgumentException('The browser pilot group is already fixed; it is not a human validation sample.');
        }
        if ($size < 1 || $size > 1000 || $seed < 0) {
            throw new InvalidArgumentException('Sample size must be 1–1000 and seed must be non-negative.');
        }
        DB::transaction(function () use ($run, $size, $seed): void {
            $current = AiEvaluationRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($current->sample !== null) {
                return;
            }
            if (! in_array($current->status, ['completed', 'completed_with_failures'], true)) {
                throw new InvalidArgumentException('Finish automatic grading before drawing a validation sample.');
            }
            $items = $this->items($current)->where('status', 'completed')->all();
            if ($items === []) {
                throw new InvalidArgumentException('No validated automatic grades are available for sampling.');
            }
            usort($items, fn ($a, $b): int => strcmp(hash('sha256', $seed.':'.$a->blind_id), hash('sha256', $seed.':'.$b->blind_id)));
            $dimensions = [];
            $available = [];
            foreach ($items as $item) {
                $dimensions[$item->id] = [$item->attempt->requested_model, $item->attempt->method,
                    $item->payload['category'], (string) $item->score];
                foreach ($dimensions[$item->id] as $axis => $value) {
                    $available[$axis][$value] = true;
                }
            }
            $selected = [];
            $covered = [];
            $strataCounts = [];
            while (count($selected) < min($size, count($items))) {
                $best = null;
                $bestPriority = null;
                foreach ($items as $item) {
                    if (isset($selected[$item->id])) {
                        continue;
                    }
                    $values = $dimensions[$item->id];
                    $newLevels = count(array_filter(array_keys($values), fn ($axis): bool => ! isset($covered[$axis][$values[$axis]])));
                    $stratum = json_encode($values, JSON_THROW_ON_ERROR);
                    $priority = [$newLevels, -($strataCounts[$stratum] ?? 0)];
                    if ($bestPriority === null || $priority > $bestPriority) {
                        $best = $item;
                        $bestPriority = $priority;
                    }
                }
                $selected[$best->id] = true;
                $values = $dimensions[$best->id];
                foreach ($values as $axis => $value) {
                    $covered[$axis][$value] = true;
                }
                $stratum = json_encode($values, JSON_THROW_ON_ERROR);
                $strataCounts[$stratum] = ($strataCounts[$stratum] ?? 0) + 1;
            }
            $coverage = [];
            foreach (['models', 'retrieval_methods', 'question_categories', 'scores'] as $axis => $label) {
                $coverage[$label] = ['covered' => count($covered[$axis]), 'available' => count($available[$axis])];
            }
            $coverage['joint_strata'] = ['covered' => count($strataCounts), 'available' => count(array_unique(array_map(fn ($v): string => json_encode($v, JSON_THROW_ON_ERROR), $dimensions)))];
            $current->forceFill(['sample' => ['version' => 'marginal-coverage-stratified-v1', 'seed' => $seed,
                'requested_size' => $size, 'size' => count($selected), 'ids' => array_keys($selected), 'coverage' => $coverage]])->save();
        });
    }

    /** @param list<array{ai: int, human: int, ai_facts: list<bool>, human_facts: list<bool>}> $pairs
     * @return array<string, mixed>
     */
    public function agreement(array $pairs): array
    {
        $matrix = array_fill(0, 3, array_fill(0, 3, 0));
        $absolute = 0;
        $factMatches = 0;
        $facts = 0;
        foreach ($pairs as $pair) {
            $matrix[$pair['ai']][$pair['human']]++;
            $absolute += abs($pair['ai'] - $pair['human']);
            if (count($pair['ai_facts']) === count($pair['human_facts'])) {
                foreach ($pair['ai_facts'] as $index => $covered) {
                    $facts++;
                    $factMatches += $covered === $pair['human_facts'][$index] ? 1 : 0;
                }
            }
        }
        $n = count($pairs);
        $exact = $matrix[0][0] + $matrix[1][1] + $matrix[2][2];
        $observed = 0;
        $expected = 0;
        for ($a = 0; $a <= 2; $a++) {
            for ($h = 0; $h <= 2; $h++) {
                $weight = (($a - $h) ** 2) / 4;
                $observed += $n === 0 ? 0 : $weight * $matrix[$a][$h] / $n;
                $expected += $n === 0 ? 0 : $weight * array_sum($matrix[$a]) * array_sum(array_column($matrix, $h)) / ($n ** 2);
            }
        }

        return ['n' => $n, 'exact_matches' => $exact, 'disagreements' => $n - $exact,
            'exact_agreement' => $n === 0 ? null : $exact / $n, 'mean_absolute_error' => $n === 0 ? null : $absolute / $n,
            'quadratic_weighted_kappa' => $expected > 0 ? 1 - $observed / $expected : null,
            'fact_decisions' => $facts, 'fact_agreement' => $facts === 0 ? null : $factMatches / $facts,
            'confusion_matrix_ai_rows_human_columns' => $matrix];
    }

    /** @return array<string, mixed> */
    public function data(AiEvaluationRun $run, int $page = 1, string $filter = 'all', bool $export = false): array
    {
        if (($run->configuration['origin'] ?? null) === 'AI-assisted') {
            throw new InvalidArgumentException('Use the browser AI-assisted report and JSON/CSV exports for this campaign.');
        }
        $items = $this->items($run);
        $humanGrades = ThesisAnswerEvaluation::query()->whereIn('thesis_experiment_attempt_id', $items->pluck('thesis_experiment_attempt_id'))
            ->get()->keyBy('thesis_experiment_attempt_id');
        $aiScores = [0, 0, 0];
        $humanScores = [0, 0, 0];
        $aiOriginal = $aiRecovered = $humanOriginal = $humanRecovered = [0, 0, 0];
        $pairs = [];
        $samplePairs = [];
        $rows = [];
        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'estimated_cost_usd' => 0.0, 'unknown_usage_calls' => 0, 'unpriced_calls' => 0];
        $needsReview = 0;
        $uncertain = 0;
        $sampleIds = $run->sample['ids'] ?? [];
        foreach ($items as $item) {
            $payload = $item->payload ?? [];
            $input = $payload['input'] ?? [];
            $result = $payload['result'] ?? null;
            $recovered = ($payload['inference_recovery'] ?? false) === true;
            foreach ($payload['history'] ?? [] as $call) {
                if (($call['submission_attempted'] ?? null) === false) {
                    continue;
                }
                foreach (['input_tokens', 'output_tokens'] as $field) {
                    $usage[$field] += $call['usage'][$field] ?? 0;
                }
                $usage['unknown_usage_calls'] += isset($call['usage']['input_tokens'], $call['usage']['output_tokens']) ? 0 : 1;
                $usage['unpriced_calls'] += isset($call['estimated_cost_usd']) ? 0 : 1;
                $usage['estimated_cost_usd'] += $call['estimated_cost_usd'] ?? 0;
            }
            $review = $item->reviews->last();
            $manual = $humanGrades->get($item->thesis_experiment_attempt_id);
            $human = $manual !== null ? ['source' => 'original_manual', 'score' => $manual->correctness,
                'fact_coverage' => $manual->details()['fact_coverage'], 'reviewer' => $manual->details()['reviewer']]
                : ($review !== null ? ['source' => 'ai_validation', 'score' => $review->score,
                    'fact_coverage' => $review->payload['fact_coverage'], 'reviewer' => 'user:'.$review->reviewer_id] : null);
            $isSample = in_array($item->id, $sampleIds, true);
            $reviewRequired = $item->status === 'completed' && ($human === null || $human['score'] === null)
                && ($item->needs_human_review || $review?->decision === 'uncertain');
            $needsReview += $reviewRequired ? 1 : 0;
            $uncertain += $review?->decision === 'uncertain' ? 1 : 0;
            if ($item->status === 'completed') {
                $aiScores[$item->score]++;
                if ($recovered) {
                    $aiRecovered[$item->score]++;
                } else {
                    $aiOriginal[$item->score]++;
                }
                if ($human !== null && $human['score'] !== null) {
                    $humanScores[$human['score']]++;
                    if ($recovered) {
                        $humanRecovered[$human['score']]++;
                    } else {
                        $humanOriginal[$human['score']]++;
                    }
                    $pair = ['ai' => $item->score, 'human' => $human['score'],
                        'ai_facts' => array_map(fn ($i): bool => in_array($i, $result['required_facts_satisfied'], true), array_keys($input['required_facts'])),
                        'human_facts' => $human['fact_coverage']];
                    $pairs[] = $pair;
                    if ($isSample) {
                        $samplePairs[] = $pair;
                    }
                }
            }
            if ($filter === 'sample' && ! $isSample || $filter === 'review' && ! $reviewRequired) {
                continue;
            }
            $row = ['id' => $item->id, 'case_identifier' => $item->blind_id, 'status' => $item->status,
                'score' => $item->score, 'needs_human_review' => $reviewRequired,
                'automatic_review_flag' => $item->needs_human_review, 'safe_error' => $item->safe_error,
                'judge_attempts' => $item->judge_attempts, 'evaluated_at' => $item->evaluated_at,
                'prompt_hash' => $item->prompt_hash, 'sampled' => $isSample, 'input' => $input, 'result' => $result,
                'inference_recovery' => $recovered,
                'human' => $human, 'latest_review' => $review === null ? null : ['decision' => $review->decision,
                    'score' => $review->score, 'reviewer_id' => $review->reviewer_id, 'payload' => $review->payload, 'created_at' => $review->created_at]];
            if ($export) {
                $row['judge_history'] = $payload['history'] ?? [];
                $row['human_review_history'] = $item->reviews->map(fn ($r): array => ['reviewer_id' => $r->reviewer_id,
                    'decision' => $r->decision, 'score' => $r->score, 'payload' => $r->payload, 'created_at' => $r->created_at])->all();
            }
            $rows[] = $row;
        }
        $total = count($rows);
        $usage['known_estimated_cost_usd'] = $usage['estimated_cost_usd'];
        if ($usage['unpriced_calls'] > 0) {
            $usage['estimated_cost_usd'] = null;
        }
        $page = max(1, min($page, max(1, (int) ceil($total / 12))));

        return ['run' => $this->runSummary($run), 'summary' => [
            'scope' => $run->scope, 'ai_only' => ['label' => 'Unverified automatic grades of all canonical successful answers', 'score_counts' => $aiScores,
                'original_protocol_score_counts' => $aiOriginal, 'recovered_score_counts' => $aiRecovered],
            'human_verified' => ['label' => 'Original manual grades or separately recorded human validations', 'score_counts' => $humanScores,
                'original_protocol_score_counts' => $humanOriginal, 'recovered_score_counts' => $humanRecovered],
            'needs_human_review' => $needsReview, 'uncertain_reviews' => $uncertain,
            'agreement_all_reviewed' => $this->agreement($pairs), 'agreement_validation_sample' => $this->agreement($samplePairs),
            'usage' => $usage, 'confidence_is_calibrated' => false,
            'sampling_note' => 'Descriptive agreement on reviewed cases; not an unbiased population accuracy estimate. Accepted grades are AI-assisted human validations.'],
            'items' => $export ? $rows : array_slice($rows, ($page - 1) * 12, 12),
            'pagination' => ['page' => $page, 'pages' => max(1, (int) ceil($total / 12)), 'total' => $total, 'filter' => $filter]];
    }
}
