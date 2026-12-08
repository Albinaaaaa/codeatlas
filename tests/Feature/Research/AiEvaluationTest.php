<?php

namespace Tests\Feature\Research;

use App\Jobs\GradeResearchAnswerJob;
use App\Models\AiEvaluation;
use App\Models\AiEvaluationReview;
use App\Models\AiEvaluationRun;
use App\Models\ResearchDataset;
use App\Models\ResearchExperiment;
use App\Models\ThesisAnswerEvaluation;
use App\Models\ThesisExperimentAttempt;
use App\Models\User;
use App\Research\AiEvaluationInput;
use App\Research\AiEvaluationReport;
use App\Research\AiEvaluationWorkflow;
use App\Research\AiJudge;
use App\Research\AiJudgeException;
use App\Research\CreateResearchExperiment;
use App\Research\ManualEvaluation;
use App\Research\PrepareResearchExperiment;
use App\Research\RunExperiments;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ResearchFixture;
use Tests\RefreshDatabase;
use Tests\TestCase;

class AiEvaluationTest extends TestCase
{
    use RefreshDatabase, ResearchFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeResearchStorage();
        Storage::fake('thesis_research');
        Queue::fake();
        config(['inertia.ssr.enabled' => false, 'thesis' => require base_path('config/thesis.php'),
            'services.ollama.url' => 'http://inference.test:11434', 'services.ollama.lock_store' => 'array',
            'ai_evaluation' => [...require base_path('config/ai_evaluation.php'), 'provider' => 'ollama',
                'model' => 'independent-judge:v1', 'url' => 'http://ollama:11434', 'requests_per_minute' => 1000,
                'input_price' => null, 'output_price' => null]]);
    }

    private function experiment(bool $mixed = false, int $questions = 1, ?int $limit = null): ResearchExperiment
    {
        $fixture = $this->researchFixture();
        $rows = [];
        for ($q = 1; $q <= $questions; $q++) {
            $row = $fixture['row'];
            $row['question_id'] = 'question-'.$q;
            $row['category'] = $q === 1 ? 'single_component' : 'cross_file';
            $row['grading_rubric'] = ['instruction' => 'Use the original 0/1/2 rubric. The integer return value must be identified.'];
            $rows[] = $row;
        }
        $raw = (string) file_get_contents($this->datasetFile($rows));
        Storage::disk('thesis_research')->put('frozen.jsonl', $raw);
        $project = $fixture['revision']->project;
        $dataset = ResearchDataset::forceCreate(['project_id' => $project->id, 'project_revision_id' => $fixture['revision']->id,
            'dataset_id' => $rows[0]['dataset_id'], 'dataset_version' => $rows[0]['dataset_version'], 'split' => 'pilot',
            'status' => 'frozen', 'questions' => $rows, 'frozen_path' => 'frozen.jsonl', 'frozen_sha256' => hash('sha256', $raw)]);
        $experiment = app(CreateResearchExperiment::class)->handle($project, $dataset, $project->owner, 1);
        app(PrepareResearchExperiment::class)->handle($experiment);
        $generated = 0;
        Http::fake(function (Request $request) use (&$generated, $mixed) {
            if (str_ends_with($request->url(), '/api/version')) {
                return Http::response(['version' => 'inference-test']);
            }
            if (str_ends_with($request->url(), '/api/tags')) {
                return Http::response(['models' => array_map(fn ($model) => ['name' => $model, 'digest' => str_repeat('a', 64)], config('thesis.models'))]);
            }
            if (str_ends_with($request->url(), '/api/show')) {
                return Http::response(['model_info' => ['qwen2.context_length' => 32768], 'template' => '{{ .Prompt }}']);
            }
            $this->assertStringEndsWith('/api/generate', $request->url());
            $generated++;
            if ($mixed && $generated === 9) {
                throw new ConnectionException('synthetic inference timeout');
            }

            return Http::response(['model' => $request['model'], 'response' => 'It returns the integer 42.',
                'done' => true, 'done_reason' => $mixed && $generated === 8 ? 'length' : 'stop', 'prompt_eval_count' => 100, 'eval_count' => 10]);
        });
        $result = app(RunExperiments::class)->run(Storage::disk('thesis_research')->path('frozen.jsonl'), 1, limit: $limit);
        $experiment->forceFill(['status' => $mixed ? 'partially_completed' : 'completed', 'completed_cases' => $result['completed'],
            'incomplete_cases' => $result['incomplete'], 'failed_cases' => $result['failed'], 'pending_cases' => $result['pending']])->save();
        Http::swap(new Factory);
        Http::preventStrayRequests();

        return $experiment->fresh();
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function grade(array $input, int $score = 2): array
    {
        return ['case_identifier' => $input['case_identifier'], 'score' => $score, 'explanation' => 'Compared with the original rubric and evidence.',
            'required_facts_satisfied' => $score === 2 ? array_keys($input['required_facts']) : [],
            'required_facts_missing' => $score === 2 ? [] : array_keys($input['required_facts']),
            'incorrect_or_unsupported_claims' => [], 'uncertainty' => 'low', 'needs_human_review' => false];
    }

    private function fakeJudge(?\Closure $reply = null, string $digest = 'judge-digest-v1'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($reply, $digest) {
            $this->assertStringStartsWith('http://ollama:11434/', $request->url());
            if (str_ends_with($request->url(), '/api/tags')) {
                return Http::response(['models' => [['name' => 'independent-judge:v1', 'digest' => $digest]]]);
            }
            if (str_ends_with($request->url(), '/api/version')) {
                return Http::response(['version' => 'judge-runtime-v1']);
            }
            if (str_ends_with($request->url(), '/api/show')) {
                return Http::response(['model_info' => ['independent.context_length' => 131072]]);
            }
            $this->assertStringEndsWith('/api/chat', $request->url());
            $input = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            if ($reply !== null) {
                return $reply($request, $input);
            }

            return $this->judgeResponse($request, $this->grade($input));
        });
    }

    /** @param array<string, mixed>|string $grade */
    private function judgeResponse(Request $request, array|string $grade): PromiseInterface
    {
        return Http::response(['model' => $request['model'], 'done' => true, 'done_reason' => 'stop',
            'message' => ['content' => is_string($grade) ? $grade : json_encode($grade, JSON_THROW_ON_ERROR)],
            'prompt_eval_count' => 400, 'eval_count' => 80]);
    }

    private function process(AiEvaluation $item, AiEvaluationRun $run): ?int
    {
        return app(AiEvaluationWorkflow::class)->process($item->id, $run->execution_identity, (string) Str::uuid());
    }

    public function test_browser_pilot_grades_are_separate_idempotent_resumable_and_exportable(): void
    {
        $experiment = $this->experiment();
        $workflow = app(AiEvaluationWorkflow::class);
        $attempt = ThesisExperimentAttempt::query()->firstOrFail();
        $manual = app(ManualEvaluation::class);
        $manual->save($experiment->experiment_identity, [$manual->identifier($attempt)], $manual->identifier($attempt),
            1, array_fill(0, count($attempt->details()['dataset_question']['required_facts']), false), $experiment->owner_id, 'Existing human grade');
        $humanBefore = ThesisAnswerEvaluation::query()->sole()->getRawOriginal();
        $experimentBefore = $experiment->getRawOriginal();
        $attemptsBefore = ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all();
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $this->actingAs($experiment->owner);
        $this->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.rubric.version', ManualEvaluation::RUBRIC)
            ->where('assisted.rubric.scores', ManualEvaluation::SCORES)->where('assisted.error', null));
        $this->post($base, ['mode' => 'assisted', 'evaluator' => ''])->assertSessionHasErrors('evaluator');
        $this->post($base, ['mode' => 'assisted', 'evaluator' => 'External assistant'])->assertSessionHasNoErrors();
        $run = AiEvaluationRun::query()->sole();
        $this->assertSame($run->id, $workflow->startAssisted($experiment, $experiment->owner_id, 'External assistant')->id);
        $this->assertArrayNotHasKey('model', $run->configuration);
        $pilot = $run->evaluations()->whereIn('blind_id', $run->configuration['pilot_ids'])->orderBy('blind_id')->get();
        $this->assertCount(5, $pilot);
        foreach ($pilot as $item) {
            $prepared = app(AiEvaluationInput::class)->prepare($experiment, $item->attempt, 'primary', true);
            $grade = ['evaluator' => 'External assistant', 'rubric_version' => ManualEvaluation::RUBRIC,
                'answer_id' => $prepared['answer_id'], 'score' => 1,
                'fact_coverage' => array_fill(0, count($prepared['required_facts']), false),
                'rationale' => '=Synthetic pilot rationale, not a research judgment.', 'needs_human_review' => true, 'review_reason' => 'Synthetic review flag'];
            $endpoint = $base.'/'.$run->id.'/grades/'.$item->id;
            $this->post($endpoint, [...$grade, 'review_reason' => ''])->assertSessionHasErrors('review_reason');
            $this->post($endpoint, [...$grade, 'fact_coverage' => []])->assertSessionHasErrors();
            $this->post($endpoint, [...$grade, 'answer_id' => (string) Str::uuid()])->assertSessionHasErrors('ai_evaluation');
            $this->post($endpoint, $grade)->assertSessionHasNoErrors();
            $beforeRetry = $item->fresh()->getRawOriginal();
            $this->post($endpoint, $grade)->assertSessionHasNoErrors();
            $this->assertSame($beforeRetry, $item->fresh()->getRawOriginal());
            $this->post($endpoint, [...$grade, 'score' => 0])->assertSessionHasErrors('ai_evaluation');
        }
        $this->assertSame(5, $run->evaluations()->where('status', 'completed')->count());
        $this->get($base.'?run='.$run->id.'&filter=pilot')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.evaluation.counts.pilot_saved', 5)->where('assisted.evaluation.items.0.grade.origin', 'AI-assisted')
            ->where('assisted.evaluation.items.0.human_validated', false));
        $this->get($base.'?run='.$run->id.'&filter=pending')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.evaluation.pagination.total', 4)->where('assisted.evaluation.items.0.status', 'pending'));
        $export = $this->get($base.'/'.$run->id.'/export?filter=pilot')->assertOk();
        $json = json_decode($export->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(5, $json['items']);
        $this->assertSame('External assistant', $json['run']['evaluator']);
        foreach ($json['items'] as $row) {
            $this->assertSame('pilot', $row['phase']);
            $this->assertSame($row['answer_id'], $row['grade']['answer_id']);
            $this->assertNotNull($row['evaluated_at']);
            $this->assertFalse($row['human_validated']);
            $this->assertCount(2, $row['input']['ground_truth_evidence']);
        }
        foreach (['requested_model', 'selected_chunks', 'retrieval_context', ...config('thesis.models')] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode(array_column($json['items'], 'input'), JSON_THROW_ON_ERROR));
        }
        $this->assertFalse($json['export']['blinded']);
        $this->assertContains($json['items'][0]['analysis']['model'], config('thesis.models'));
        $csv = $this->get($base.'/'.$run->id.'/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('answer_id,origin,evaluator,rubric_version,phase,score,fact_coverage,rationale', $csv);
        $this->assertStringContainsString("'=Synthetic pilot rationale", $csv);
        $this->assertDatabaseCount('ai_evaluation_reviews', 0);
        $this->assertDatabaseCount('thesis_answer_evaluations', 1);
        $this->assertSame($humanBefore, ThesisAnswerEvaluation::query()->sole()->getRawOriginal());
        $this->assertSame($experimentBefore, $experiment->fresh()->getRawOriginal());
        $this->assertSame($attemptsBefore, ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all());
        $this->post($base.'/'.$run->id.'/resume')->assertSessionHasErrors('ai_evaluation');
        $this->post($base.'/'.$run->id.'/reviews/'.$pilot->first()->id, ['decision' => 'accept'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ai_evaluation_reviews', 1);
        $this->process($pilot->first(), $run);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_assisted_human_adjudication_preserves_originals_and_exports_latest_decisions_and_agreement(): void
    {
        $experiment = $this->experiment();
        $workflow = app(AiEvaluationWorkflow::class);
        $input = app(AiEvaluationInput::class);
        $run = $workflow->startAssisted($experiment, $experiment->owner_id, 'External assistant');
        $items = $run->evaluations()->orderBy('blind_id')->get();
        foreach ($items as $index => $item) {
            $prepared = $input->prepare($experiment, $item->attempt, 'primary', true);
            $workflow->saveAssisted($run, $item, $experiment->owner_id, ['evaluator' => 'External assistant',
                'rubric_version' => ManualEvaluation::RUBRIC, 'answer_id' => $prepared['answer_id'], 'score' => 2,
                'fact_coverage' => [true], 'rationale' => 'Synthetic AI judgment.',
                'needs_human_review' => $index < 3, 'review_reason' => $index < 3 ? 'Inspect evidence.' : '']);
        }
        $originals = [
            'experiment' => $experiment->fresh()->getRawOriginal(), 'dataset' => $experiment->dataset->getRawOriginal(),
            'run' => $run->fresh()->getRawOriginal(), 'dataset_bytes' => Storage::disk('thesis_research')->get('frozen.jsonl'),
            'attempts' => ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all(),
            'grades' => $run->evaluations()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all(),
        ];
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $endpoint = $base.'/'.$run->id.'/reviews/';
        $this->actingAs($experiment->owner);
        $this->get($base.'?run='.$run->id.'&filter=review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.evaluation.pagination.total', 3)->where('assisted.evaluation.human_review.flagged_remaining', 3)
            ->where('assisted.evaluation.items.0.input.generated_answer', 'It returns the integer 42.')
            ->where('assisted.evaluation.items.0.grade.score', 2)->has('assisted.evaluation.items.0.input.ground_truth_evidence', 2));
        $this->post($endpoint.$items[0]->id, ['decision' => 'accept'])->assertSessionHasNoErrors();
        $this->post($endpoint.$items[0]->id, ['decision' => 'accept'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ai_evaluation_reviews', 1);
        $correction = ['decision' => 'correct', 'score' => 0, 'fact_coverage' => [false], 'notes' => '=Unsupported conclusion.'];
        $this->post($endpoint.$items[1]->id, [...$correction, 'notes' => ''])->assertSessionHasErrors('notes');
        $this->post($endpoint.$items[1]->id, [...$correction, 'score' => 3])->assertSessionHasErrors('score');
        $this->post($endpoint.$items[1]->id, [...$correction, 'fact_coverage' => []])->assertSessionHasErrors('ai_evaluation');
        $this->post($endpoint.$items[1]->id, $correction)->assertSessionHasNoErrors();
        $this->get($base.'?run='.$run->id.'&filter=review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.evaluation.pagination.total', 1)->where('assisted.evaluation.human_review.reviewed', 2)
            ->where('assisted.evaluation.human_review.flagged_remaining', 1));
        $this->get($base.'?run='.$run->id.'&filter=reviewed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assisted.evaluation.pagination.total', 2)->where('assisted.evaluation.items.0.human_validated', true)
            ->where('assisted.evaluation.items.0.latest_review.status', 'human_validated')
            ->where('assisted.evaluation.items.0.latest_review.reviewer_id', $experiment->owner_id));
        $report = app(AiEvaluationReport::class);
        $sample = $report->assistedData($run, $input, filter: 'sample');
        $sampleIds = $sample['human_review']['sample']['ids'];
        $this->assertCount(6, $sampleIds);
        $this->assertSame(6, $sample['pagination']['total']);
        $this->assertSame($sampleIds, $report->assistedData($run, $input)['human_review']['sample']['ids']);
        $this->post($endpoint.$sampleIds[0], ['decision' => 'accept', 'notes' => 'Independently checked the frozen evidence.'])->assertSessionHasNoErrors();
        // Only the latest adjudication counts; unresolved decisions do not validate an answer.
        $this->post($endpoint.$items[0]->id, ['decision' => 'uncertain', 'notes' => 'Reopened.'])->assertSessionHasNoErrors();
        $reopened = $report->assistedData($run, $input, filter: 'review');
        $this->assertSame(2, $reopened['pagination']['total']);
        $this->post($endpoint.$items[0]->id, ['decision' => 'accept'])->assertSessionHasNoErrors();
        $json = json_decode($this->get($base.'/'.$run->id.'/export')->assertOk()->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $summary = $json['human_review'];
        $this->assertSame(3, $summary['reviewed']);
        $this->assertSame(6, $summary['remaining']);
        $this->assertSame(1, $summary['flagged_remaining']);
        $this->assertSame(3, $summary['agreement_all_reviewed']['n']);
        $this->assertSame(1, $summary['agreement_all_reviewed']['disagreements']);
        $this->assertEqualsWithDelta(2 / 3, $summary['agreement_all_reviewed']['exact_agreement'], 0.0001);
        $this->assertSame(1, $summary['agreement_validation_sample']['n']);
        $row = collect($json['items'])->firstWhere('id', $items[1]->id);
        $this->assertSame(2, $row['grade']['score']);
        $this->assertSame(0, $row['latest_review']['score']);
        $this->assertSame('human_validated', $row['latest_review']['payload']['status']);
        $this->assertSame($experiment->owner->name, $row['latest_review']['reviewer']);
        $this->assertNotNull($row['latest_review']['created_at']);
        $this->assertCount(3, collect($json['items'])->firstWhere('id', $items[0]->id)['human_review_history']);
        $csv = $this->get($base.'/'.$run->id.'/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('human_score,human_decision,human_status,human_reviewer_id', $csv);
        $this->assertStringContainsString('agreement_all_reviewed', $csv);
        $this->assertStringContainsString("'=Unsupported conclusion.", $csv);
        $this->actingAs(User::factory()->create())->post($endpoint.$items[2]->id, ['decision' => 'accept'])->assertForbidden();
        $this->actingAs($experiment->owner);
        $otherRun = $workflow->startAssisted($experiment, $experiment->owner_id, 'Other evaluator');
        $this->post($base.'/'.$otherRun->id.'/reviews/'.$items[2]->id, ['decision' => 'accept'])->assertNotFound();
        $pending = $otherRun->evaluations()->firstOrFail();
        $this->post($base.'/'.$otherRun->id.'/reviews/'.$pending->id, ['decision' => 'accept'])->assertSessionHasErrors('ai_evaluation');
        $this->assertSame($originals['experiment'], $experiment->fresh()->getRawOriginal());
        $this->assertSame($originals['dataset'], $experiment->dataset->fresh()->getRawOriginal());
        $this->assertSame($originals['run'], $run->fresh()->getRawOriginal());
        $this->assertSame($originals['dataset_bytes'], Storage::disk('thesis_research')->get('frozen.jsonl'));
        $this->assertSame($originals['attempts'], ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all());
        $this->assertSame($originals['grades'], $run->evaluations()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all());
        $this->assertDatabaseCount('thesis_answer_evaluations', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_browser_evidence_unavailability_is_explicit_and_never_replaced_with_retrieval(): void
    {
        $experiment = $this->experiment();
        $attempt = ThesisExperimentAttempt::query()->firstOrFail();
        $path = $attempt->revision->metadata['snapshot']['path'].'/gold-location-only.txt';
        Storage::disk('repository_snapshots')->delete($path);
        $run = app(AiEvaluationWorkflow::class)->startAssisted($experiment, $experiment->owner_id, 'External assistant');
        $data = app(AiEvaluationReport::class)->assistedData($run, app(AiEvaluationInput::class));
        $input = $data['items'][0]['input'];
        $this->assertCount(1, $input['ground_truth_evidence']);
        $this->assertSame('gold-location-only.txt', $input['unavailable_evidence'][0]['path']);
        $this->assertSame($attempt->project_revision_id, $input['revision_id']);
        $this->assertStringContainsString('missing', $input['unavailable_evidence'][0]['reason']);
        $this->assertArrayNotHasKey('selected_chunks', $input);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    #[DataProvider('analysisExportQuestions')]
    public function test_analysis_export_joins_exact_answers_without_multiplying_histories_or_reviews(string $questionId, string $expectedCategory): void
    {
        $experiment = $this->experiment(questions: 2);
        $failure = ThesisExperimentAttempt::query()
            ->where('project_id', $experiment->project_id)
            ->where('experiment_key', $experiment->experiment_identity)
            ->where('question_id', $questionId)
            ->where('requested_model', 'qwen2.5-coder:1.5b')
            ->where('method', 'baseline')
            ->where('repetition_index', 1)
            ->sole();
        $details = $failure->details();
        $success = $failure->replicate();
        $success->attempt_id = (string) Str::uuid();
        $details['inference']['actual_metrics'] = ['prompt_eval_count' => 111, 'eval_count' => 22, 'total_duration' => 123000000];
        $details['inference']['timings_ms'] = ['inference_wall' => 8.5, 'total_wall' => 9.5];
        $details['execution']['recovery'] = ['version' => 'extended-limits-v1', 'previous_attempt_id' => $failure->id];
        $success->payload = $details;
        $success->save();
        $details['inference']['actual_metrics'] = [];
        $details['inference']['error'] = ['type' => 'SyntheticTimeout', 'stage' => 'inference', 'message' => 'cURL error 28: timed out'];
        $details['inference']['completion']['status'] = 'failed';
        unset($details['execution']['recovery']);
        $failure->forceFill(['status' => 'failed', 'payload' => $details])->save();
        $workflow = app(AiEvaluationWorkflow::class);
        $input = app(AiEvaluationInput::class);
        $run = $workflow->startAssisted($experiment, $experiment->owner_id, 'Explicit synthetic evaluator');
        foreach ($run->evaluations()->get() as $item) {
            $prepared = $input->prepare($experiment, $item->attempt, 'primary', true);
            $workflow->saveAssisted($run, $item, $experiment->owner_id, ['evaluator' => 'Explicit synthetic evaluator',
                'rubric_version' => ManualEvaluation::RUBRIC, 'answer_id' => $item->attempt->attempt_id, 'score' => 1,
                'fact_coverage' => array_fill(0, count($prepared['required_facts']), false),
                'rationale' => "Synthetic rationale, with comma\nand newline", 'needs_human_review' => true, 'review_reason' => 'Synthetic']);
        }
        $reviewed = $run->evaluations()->where('thesis_experiment_attempt_id', $success->id)->sole();
        foreach ([0, 1] as $score) {
            AiEvaluationReview::forceCreate(['ai_evaluation_id' => $reviewed->id, 'reviewer_id' => $experiment->owner_id,
                'decision' => 'correct', 'score' => $score, 'payload' => ['fact_coverage' => [false], 'notes' => 'Synthetic review']]);
        }
        $before = AiEvaluation::query()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all();
        $path = $failure->revision->metadata['snapshot']['path'].'/gold-location-only.txt';
        Storage::disk('repository_snapshots')->put($path, 'Changed after grading; must not replace saved input.');
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $this->actingAs($experiment->owner);
        $json = json_decode($this->get($base.'/'.$run->id.'/export?format=json&filter=completed')->assertOk()
            ->assertDownload('ai-assisted-'.$run->id.'-completed.json')->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(18, $json['validation']['rows']);
        $this->assertSame(18, $json['validation']['unique_answers']);
        $this->assertSame(0, $json['validation']['duplicate_answers']);
        $this->assertTrue($json['validation']['complete_matrix']);
        $this->assertCount(9, $json['validation']['combinations']);
        foreach ($json['validation']['combinations'] as $combination) {
            $this->assertSame(2, $combination['answers']);
            $this->assertSame(2, $combination['unique_questions']);
        }
        $row = collect($json['items'])->firstWhere('answer_id', $success->attempt_id);
        $this->assertSame($success->id, $row['analysis']['canonical_attempt_id']);
        $this->assertSame($questionId, $row['analysis']['question_id']);
        $this->assertSame($expectedCategory, $row['analysis']['question_category']);
        $this->assertSame('successful', $row['analysis']['canonical_status']);
        $this->assertTrue($row['human_validated']);
        $this->assertSame(2, $row['analysis']['attempt_count']);
        $this->assertSame(1, $row['analysis']['retry_count']);
        $this->assertSame(111, $row['analysis']['generation']['actual_input_tokens']);
        $this->assertSame(22, $row['analysis']['generation']['actual_output_tokens']);
        $this->assertSame(8.5, $row['analysis']['generation']['inference_wall_ms']);
        $this->assertSame($failure->attempt_id, $row['analysis']['generation']['recovery']['previous_answer_id']);
        $this->assertNull($row['analysis']['difficulty']);
        $this->assertNull($json['export']['evaluator_metrics']['input_tokens']);
        $history = $row['analysis']['attempt_history'];
        $this->assertSame([$failure->attempt_id, $success->attempt_id], array_column($history, 'answer_id'));
        $this->assertNull($history[0]['generation']['actual_input_tokens']);
        $this->assertSame('cURL error 28: timed out', $history[0]['generation']['error']['message']);
        $this->assertContains('actual_input_tokens', $history[0]['generation']['unavailable_fields']);
        $this->assertCount(2, $row['input']['ground_truth_evidence']);
        $this->assertStringNotContainsString('Changed after grading', json_encode($row['input'], JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('analysis', app(AiEvaluationReport::class)->assistedData($run, $input, filter: 'completed')['items'][0]);
        $csv = $this->get($base.'/'.$run->id.'/export?format=csv&filter=completed')->assertOk()
            ->assertDownload('ai-assisted-'.$run->id.'-completed.csv')->streamedContent();
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        $headers = fgetcsv($stream, escape: '');
        $rows = [];
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = array_combine($headers, $cells);
        }
        fclose($stream);
        $this->assertCount(18, $rows);
        $this->assertCount(18, array_unique(array_column($rows, 'answer_id')));
        $csvRow = collect($rows)->firstWhere('answer_id', $success->attempt_id);
        $this->assertSame('111', $csvRow['generation_actual_input_tokens']);
        $this->assertSame('', $csvRow['evaluator_input_tokens']);
        $this->assertSame($row['grade']['rationale'], $csvRow['rationale']);
        $this->assertSame($history[0]['answer_id'], json_decode($csvRow['attempt_history'], true)[0]['answer_id']);
        $this->assertSame($before, AiEvaluation::query()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** @return array<string, array{string, string}> */
    public static function analysisExportQuestions(): array
    {
        return [
            'question-1' => ['question-1', 'single_component'],
            'question-2' => ['question-2', 'cross_file'],
        ];
    }

    public function test_browser_grades_reject_foreign_campaign_and_changed_frozen_data(): void
    {
        $experiment = $this->experiment();
        $run = app(AiEvaluationWorkflow::class)->startAssisted($experiment, $experiment->owner_id, 'External assistant');
        $item = $run->evaluations()->firstOrFail();
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $grade = ['evaluator' => 'External assistant', 'rubric_version' => ManualEvaluation::RUBRIC,
            'answer_id' => $item->attempt->attempt_id, 'score' => 0,
            'fact_coverage' => array_fill(0, count($item->attempt->details()['dataset_question']['required_facts']), false),
            'rationale' => 'Synthetic test', 'needs_human_review' => false];
        $this->actingAs(User::factory()->create())->post($base.'/'.$run->id.'/grades/'.$item->id, $grade)->assertForbidden();
        $this->actingAs($experiment->owner);
        $otherRun = app(AiEvaluationWorkflow::class)->startAssisted($experiment, $experiment->owner_id, 'Another explicit test evaluator');
        $this->post($base.'/'.$otherRun->id.'/grades/'.$item->id, $grade)->assertNotFound();
        $this->post($base.'/'.$run->id.'/grades/'.$item->id, [...$grade, 'rubric_version' => '9.9.9'])->assertSessionHasErrors('ai_evaluation');
        Storage::disk('thesis_research')->append('frozen.jsonl', 'changed');
        $this->post($base.'/'.$run->id.'/grades/'.$item->id, $grade)->assertSessionHasErrors('ai_evaluation');
        $this->assertSame(0, $run->evaluations()->where('status', 'completed')->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_judge_input_is_blind_and_uses_exact_frozen_rubric_and_ground_truth_evidence(): void
    {
        $experiment = $this->experiment();
        $before = $experiment->getRawOriginal();
        $attempts = ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all();
        $this->fakeJudge(function (Request $request, array $input) {
            $serialized = json_encode($request['messages'], JSON_THROW_ON_ERROR);
            foreach ([...config('thesis.models'), ...config('thesis.methods'), 'requested_model', 'selected_chunks', 'model_provenance', 'repetition_index'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $serialized);
            }
            $this->assertSame(ManualEvaluation::SCORES, $input['rubric']['scores']);
            $this->assertSame(ManualEvaluation::RUBRIC, $input['rubric']['version']);
            $this->assertSame('Use the original 0/1/2 rubric. The integer return value must be identified.', $input['rubric']['question_rubric']['grading_rubric']['instruction']);
            $this->assertCount(2, $input['ground_truth_evidence']);
            $this->assertSame('gold-location-only.txt', $input['ground_truth_evidence'][1]['path']);
            $this->assertSame('It returns the integer 42.', $input['generated_answer']);
            $this->assertSame('primary', $input['assessment_scope']);

            return $this->judgeResponse($request, $this->grade($input));
        });
        $workflow = app(AiEvaluationWorkflow::class);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $this->assertSame($run->id, $workflow->start($experiment, $experiment->owner_id)->id);
        Queue::assertPushed(GradeResearchAnswerJob::class, 9);
        Http::assertNothingSent();
        $item = $run->evaluations()->firstOrFail();
        $this->assertNull($this->process($item, $run));
        $saved = $item->fresh();
        $this->assertSame('completed', $saved->status);
        $this->assertSame(2, $saved->score);
        $this->assertSame(1, $saved->judge_attempts);
        $this->assertSame('judge-digest-v1', $run->fresh()->provider_identity['digest']);
        $history = $saved->payload['history'][0];
        $this->assertIsString($history['raw_output']);
        $this->assertSame(AiJudge::PROMPT_VERSION, $history['prompt_version']);
        $this->assertSame($history['prompt_hash'], $saved->prompt_hash);
        $this->assertSame(['input_tokens' => 400, 'output_tokens' => 80], $history['usage']);
        $this->assertNull($history['estimated_cost_usd']);
        $this->process($item, $run);
        $this->assertSame(1, $saved->fresh()->judge_attempts);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/api/chat')));
        $this->assertSame($before, $experiment->fresh()->getRawOriginal());
        $this->assertSame($attempts, ThesisExperimentAttempt::query()->orderBy('id')->get()->map(fn ($a) => $a->getRawOriginal())->all());
        $this->assertDatabaseCount('thesis_answer_evaluations', 0);
    }

    public function test_only_successful_canonical_cases_are_graded_and_diagnostics_remain_separate(): void
    {
        $experiment = $this->experiment(mixed: true);
        $workflow = app(AiEvaluationWorkflow::class);
        $plan = $workflow->plan($experiment);
        $this->assertSame(['successful' => 7, 'incomplete' => 1, 'failed' => 1, 'missing' => 0], $plan['counts']);
        $this->assertCount(7, $plan['attempts']);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $this->fakeJudge();
        foreach ($run->evaluations()->get() as $item) {
            $this->process($item, $run);
        }
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(7, AiEvaluation::query()->where('status', 'completed')->count());
        $diagnostic = $workflow->start($experiment, $experiment->owner_id, scope: 'diagnostic');
        $this->assertSame(1, $diagnostic->evaluations()->count());
        $item = $diagnostic->evaluations()->sole();
        $this->assertSame('incomplete', $item->attempt->status);
        $this->process($item, $diagnostic);
        $this->assertTrue($item->fresh()->needs_human_review);
        $this->assertSame('diagnostic', $item->fresh()->payload['input']['assessment_scope']);
        $this->assertSame(1, ThesisExperimentAttempt::query()->where('status', 'failed')->count());
        $this->assertSame(1, ThesisExperimentAttempt::query()->where('status', 'incomplete')->count());
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/api/generate'));
    }

    public function test_manual_grades_are_preserved_and_reviews_are_append_only_with_separate_agreement(): void
    {
        $experiment = $this->experiment();
        $attempt = ThesisExperimentAttempt::query()->orderBy('id')->firstOrFail();
        $manual = app(ManualEvaluation::class);
        $blind = $manual->identifier($attempt);
        $manual->save($experiment->experiment_identity, [$blind], $blind, 1, [false], $experiment->owner_id, 'Original human judgment.');
        $original = ThesisAnswerEvaluation::query()->sole()->getRawOriginal();
        $workflow = app(AiEvaluationWorkflow::class);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $this->fakeJudge();
        foreach ($run->evaluations()->get() as $item) {
            $this->process($item, $run);
        }
        $items = $run->evaluations()->orderBy('id')->get();
        $workflow->review($run, $items[0], $experiment->owner_id, 'accept');
        $workflow->review($run, $items[0], $experiment->owner_id, 'accept');
        $this->assertDatabaseCount('ai_evaluation_reviews', 1);
        $workflow->review($run, $items[1], $experiment->owner_id, 'correct', 0, [false], 'Core conclusion is unsupported.');
        $workflow->review($run, $items[2], $experiment->owner_id, 'uncertain', notes: 'Evidence needs further inspection.');
        $this->assertTrue(AiEvaluationReview::query()->where('decision', 'correct')->sole()->payload['score_disagreement']);
        $this->assertSame($original, ThesisAnswerEvaluation::query()->sole()->getRawOriginal());
        $data = app(AiEvaluationReport::class)->data($run->fresh(), export: true);
        $this->assertSame([0, 0, 9], $data['summary']['ai_only']['score_counts']);
        $this->assertSame([1, 1, 0], $data['summary']['human_verified']['score_counts']);
        $this->assertSame(2, $data['summary']['agreement_all_reviewed']['disagreements']);
        $this->assertSame(1, $data['summary']['uncertain_reviews']);
        $this->assertSame('original_manual', $data['items'][0]['human']['source']);
        $this->assertDatabaseCount('thesis_answer_evaluations', 1);
        $this->assertNull($experiment->fresh()->getAttribute('results_unlocked_at'));
    }

    public function test_pause_resume_recovers_interruption_and_old_jobs_cannot_overwrite_final_grades(): void
    {
        $experiment = $this->experiment();
        $workflow = app(AiEvaluationWorkflow::class);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $item = $run->evaluations()->firstOrFail();
        $oldExecution = $run->execution_identity;
        $workflow->pause($run);
        $this->fakeJudge();
        $this->assertNull($workflow->process($item->id, $oldExecution, 'old-token'));
        Http::assertNothingSent();
        $workflow->resume($run);
        $run->refresh();
        $this->assertNotSame($oldExecution, $run->execution_identity);
        $this->assertNull($workflow->process($item->id, $oldExecution, 'old-token'));
        $token = (string) Str::uuid();
        $item->forceFill(['status' => 'running', 'claim_token' => $token,
            'claimed_at' => now()->subSeconds(GradeResearchAnswerJob::TIMEOUT + 61), 'judge_attempts' => 1, 'round_attempts' => 1])->save();
        $summary = app(AiEvaluationReport::class)->runSummary($run->fresh());
        $this->assertSame(0, $summary['in_flight']);
        $this->assertSame(1, $summary['stale_running']);
        $workflow->pause($run);
        $workflow->resume($run);
        $run->refresh();
        $this->process($item, $run);
        $saved = $item->fresh()->getRawOriginal();
        $workflow->finish($item->id, $oldExecution, $token, ['error' => 'late_worker_failure']);
        $workflow->finish($item->id, $run->execution_identity, $token, ['error' => 'late_worker_failure']);
        $this->assertSame($saved, $item->fresh()->getRawOriginal());
        $this->assertSame(2, $item->fresh()->judge_attempts);
        $this->assertSame('completed', $item->fresh()->status);
        $unclaimed = $run->evaluations()->where('status', 'pending')->firstOrFail();
        $job = new GradeResearchAnswerJob($unclaimed->id, $run->execution_identity);
        $job->failed(new \RuntimeException('worker failed before claiming'));
        $this->assertSame('failed', $unclaimed->fresh()->status);
        $this->assertSame('judge_worker_interrupted', $unclaimed->fresh()->safe_error);
    }

    public function test_transient_failures_retry_with_bounded_history_and_permanent_failures_require_explicit_resume(): void
    {
        $experiment = $this->experiment();
        $workflow = app(AiEvaluationWorkflow::class);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $calls = 0;
        $this->fakeJudge(function (Request $request, array $input) use (&$calls) {
            return ++$calls < 3 ? Http::response(['error' => 'temporary'], 503) : $this->judgeResponse($request, $this->grade($input));
        });
        $item = $run->evaluations()->firstOrFail();
        $this->assertSame(15, $this->process($item, $run));
        $this->assertSame(30, $this->process($item, $run));
        $this->assertNull($this->process($item, $run));
        $this->assertSame('completed', $item->fresh()->status);
        $this->assertCount(3, $item->fresh()->payload['history']);
        $other = $run->evaluations()->where('status', 'pending')->firstOrFail();
        $this->fakeJudge(fn () => Http::response(['error' => 'temporary'], 429));
        foreach ([15, 30, null] as $delay) {
            $this->assertSame($delay, $this->process($other, $run));
        }
        $this->assertSame('failed', $other->fresh()->status);
        $this->process($other, $run);
        $this->assertSame(3, $other->fresh()->judge_attempts);
        $workflow->resume($run);
        $this->fakeJudge();
        $this->process($other, $run->fresh());
        $this->assertSame(4, $other->fresh()->judge_attempts);
        $this->assertSame('completed', $other->fresh()->status);
    }

    public function test_rate_limit_and_shared_lock_do_not_submit_or_consume_case_attempts(): void
    {
        $experiment = $this->experiment();
        config(['ai_evaluation.requests_per_minute' => 1]);
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
        $this->fakeJudge();
        $items = $run->evaluations()->orderBy('id')->get();
        $lock = Cache::store('array')->lock('codeatlas:ollama-inference', 1000);
        $this->assertTrue($lock->get());
        $this->assertSame(10, $this->process($items[0], $run));
        Http::assertNothingSent();
        $lock->release();
        $this->process($items[0], $run);
        $this->assertGreaterThan(0, $this->process($items[1], $run));
        $this->assertSame(0, $items[1]->fresh()->judge_attempts);
        $this->assertSame('pending', $items[1]->fresh()->status);
        RateLimiter::clear('ai-judge:'.hash('sha256', 'ollama:http://ollama:11434'));
    }

    #[DataProvider('invalidGrades')]
    public function test_invalid_judge_results_are_rejected_without_creating_final_scores(string $kind): void
    {
        $input = ['case_identifier' => str_repeat('a', 64), 'required_facts' => ['fact'], 'answer_is_truncated' => false];
        $grade = $this->grade($input);
        $raw = match ($kind) {
            'json' => 'not JSON', 'fenced' => '```json'.json_encode($grade).'```',
            'score' => json_encode([...$grade, 'score' => 3]), 'string_score' => json_encode([...$grade, 'score' => '2']),
            'case' => json_encode([...$grade, 'case_identifier' => str_repeat('b', 64)]),
            'duplicate_fact' => json_encode([...$grade, 'required_facts_missing' => [0]]),
            'missing_fact' => json_encode([...$grade, 'required_facts_satisfied' => []]),
            'confidence' => json_encode([...$grade, 'confidence' => 0.99]),
            default => json_encode([...$grade, 'needs_human_review' => 'false']),
        };
        $this->expectException(AiJudgeException::class);
        app(AiJudge::class)->validate($raw, $input);
    }

    public static function invalidGrades(): array
    {
        return array_map(fn ($kind): array => [$kind], ['json', 'fenced', 'score', 'string_score', 'case', 'duplicate_fact', 'missing_fact', 'confidence', 'boolean']);
    }

    public function test_uncertainty_is_not_a_probability_and_invalid_output_is_persisted_for_audit(): void
    {
        $experiment = $this->experiment();
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
        $this->fakeJudge(fn (Request $r, array $input) => $this->judgeResponse($r, [...$this->grade($input), 'uncertainty' => 'high']));
        $item = $run->evaluations()->firstOrFail();
        $this->process($item, $run);
        $this->assertSame(2, $item->fresh()->score);
        $this->assertTrue($item->fresh()->needs_human_review);
        $this->assertFalse($item->fresh()->payload['result']['judge_needs_human_review']);
        $this->fakeJudge(fn (Request $r) => $this->judgeResponse($r, '{invalid-json'));
        $other = $run->evaluations()->where('status', 'pending')->firstOrFail();
        $this->process($other, $run);
        $this->assertSame('failed', $other->fresh()->status);
        $this->assertNull($other->fresh()->score);
        $this->assertSame('{invalid-json', $other->fresh()->payload['history'][0]['raw_output']);
        $this->fakeJudge(fn () => Http::response('invalid-transport-json', 200));
        $badTransport = $run->evaluations()->where('status', 'pending')->firstOrFail();
        $this->process($badTransport, $run);
        $this->assertSame('failed', $badTransport->fresh()->status);
        $this->assertSame('invalid-transport-json', $badTransport->fresh()->payload['history'][0]['raw_transport_output']);
    }

    public function test_external_provider_requires_opt_in_and_never_persists_credentials(): void
    {
        $experiment = $this->experiment();
        config(['ai_evaluation.provider' => 'openai-compatible', 'ai_evaluation.url' => 'https://judge.example/v1',
            'ai_evaluation.api_key' => 'test-only-placeholder', 'ai_evaluation.model' => 'independent-snapshot-2026-01-01',
            'ai_evaluation.input_price' => '1.00', 'ai_evaluation.output_price' => '2.00']);
        try {
            app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
            $this->fail('External content sharing must require explicit opt-in.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('opt-in', $error->getMessage());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_evaluation_runs', 0);
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id, true);
        $this->assertNotNull($run->external_opt_in_at);
        $this->assertStringNotContainsString('test-only-placeholder', json_encode($run->configuration));
        Http::fake(['https://judge.example/v1/chat/completions' => function (Request $request) {
            $input = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('json_schema', $request['response_format']['type']);

            return Http::response(['model' => 'independent-snapshot-2026-01-01', 'choices' => [['finish_reason' => 'stop',
                'message' => ['content' => json_encode($this->grade($input), JSON_THROW_ON_ERROR)]]],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]]);
        }]);
        $item = $run->evaluations()->firstOrFail();
        $this->process($item, $run);
        $this->assertSame('completed', $item->fresh()->status);
        $this->assertSame(0.0002, $item->fresh()->payload['history'][0]['estimated_cost_usd']);
        $this->assertStringNotContainsString('test-only-placeholder', json_encode($item->fresh()->payload));
    }

    public function test_stratified_sample_review_and_export_keep_generator_identities_hidden(): void
    {
        $experiment = $this->experiment(questions: 2);
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
        $counter = 0;
        $this->fakeJudge(function (Request $r, array $input) use (&$counter) {
            return $this->judgeResponse($r, $this->grade($input, $counter++ % 3));
        });
        foreach ($run->evaluations()->get() as $item) {
            $this->process($item, $run);
        }
        $report = app(AiEvaluationReport::class);
        $report->sample($run->fresh(), 12, 42);
        $run->refresh();
        $this->assertCount(12, $run->sample['ids']);
        foreach (['models' => 3, 'retrieval_methods' => 3, 'question_categories' => 2, 'scores' => 3] as $axis => $levels) {
            $this->assertSame(['covered' => $levels, 'available' => $levels], $run->sample['coverage'][$axis]);
        }
        $selection = $run->sample;
        $report->sample($run, 1, 99);
        $this->assertSame($selection, $run->fresh()->sample);
        $sampleItem = $run->evaluations()->findOrFail($selection['ids'][0]);
        app(AiEvaluationWorkflow::class)->review($run, $sampleItem, $experiment->owner_id, 'accept');
        $data = $report->data($run, filter: 'sample', export: true);
        $this->assertSame(1, $data['summary']['agreement_validation_sample']['n']);
        $this->assertCount(12, $data['items']);
        $serialized = json_encode($data, JSON_THROW_ON_ERROR);
        foreach ([...config('thesis.models'), ...config('thesis.methods'), 'requested_model'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $serialized);
        }
        $this->actingAs($experiment->owner);
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $this->get($base.'?mode=automatic&run='.$run->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('projects/research/experiments/ai-evaluate')->where('evaluation.run.id', $run->id)
            ->where('evaluation.run.counts.completed', 18)->has('evaluation.items', 12));
        $this->get($base.'/'.$run->id.'/export')->assertOk()->assertDownload('ai-evaluation-'.$run->id.'.json')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_configuration_changes_and_foreign_project_access_are_rejected(): void
    {
        $experiment = $this->experiment();
        $this->actingAs($experiment->owner);
        $base = '/projects/'.$experiment->project_id.'/research/experiments/'.$experiment->id.'/ai-evaluation';
        $this->post($base, ['scope' => 'primary', 'configuration_hash' => str_repeat('0', 64)])->assertSessionHasErrors('ai_evaluation');
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_evaluation_runs', 0);
        $config = app(AiJudge::class)->configuration();
        $this->post($base, ['scope' => 'primary', 'configuration_hash' => hash('sha256', json_encode($config, JSON_THROW_ON_ERROR))])->assertSessionHasNoErrors();
        $run = AiEvaluationRun::query()->sole();
        $this->actingAs(User::factory()->create())->get($base)->assertForbidden();
        $other = $experiment->owner->projects()->create(['name' => 'Other', 'slug' => 'other']);
        $this->actingAs($experiment->owner)->post('/projects/'.$other->id.'/research/experiments/'.$experiment->id.'/ai-evaluation/'.$run->id.'/pause')->assertNotFound();
    }

    public function test_read_only_cli_status_never_calls_judge_or_creates_runs(): void
    {
        $experiment = $this->experiment(mixed: true);
        $this->artisan('research:ai-evaluate', ['experiment' => $experiment->id])->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ai_evaluation_runs', 0);
    }

    public function test_missing_answers_and_later_incomplete_retries_are_never_additional_grade_zero_cases(): void
    {
        $experiment = $this->experiment(limit: 7);
        $original = ThesisExperimentAttempt::query()->firstOrFail();
        $retry = $original->replicate();
        $retry->forceFill(['attempt_id' => (string) Str::uuid(), 'status' => 'incomplete'])->save();
        $workflow = app(AiEvaluationWorkflow::class);
        $plan = $workflow->plan($experiment);
        $this->assertCount(7, $plan['attempts']);
        $this->assertSame(2, $plan['counts']['missing']);
        $this->assertSame(0, $plan['counts']['incomplete']);
        $this->assertSame([], $workflow->plan($experiment, 'diagnostic')['attempts']);
        $run = $workflow->start($experiment, $experiment->owner_id);
        $this->fakeJudge();
        foreach ($run->evaluations()->get() as $item) {
            $this->process($item, $run);
        }
        $data = app(AiEvaluationReport::class)->data($run->fresh());
        $this->assertSame([0, 0, 7], $data['summary']['ai_only']['score_counts']);
        $this->assertSame(2, $data['run']['case_counts']['missing']);
    }

    public function test_changed_judge_versions_and_changed_evidence_fail_without_overwriting_grades(): void
    {
        $experiment = $this->experiment();
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
        $items = $run->evaluations()->orderBy('id')->get();
        $this->fakeJudge();
        $this->process($items[0], $run);
        $saved = $items[0]->fresh()->getRawOriginal();
        $this->fakeJudge(digest: 'different-weights');
        $this->process($items[1], $run);
        $this->assertSame('failed', $items[1]->fresh()->status);
        $this->assertSame('judge_model_version_changed', $items[1]->fresh()->safe_error);
        $this->assertNull($items[1]->fresh()->score);
        $this->assertSame($saved, $items[0]->fresh()->getRawOriginal());
        $this->fakeJudge();
        $path = $experiment->dataset->revision->metadata['snapshot']['path'].'/answer.php';
        Storage::disk('repository_snapshots')->put($path, '<?php // tampered evidence');
        $this->process($items[2], $run);
        Http::assertNothingSent();
        $this->assertSame('frozen_input_unavailable', $items[2]->fresh()->safe_error);
        $this->assertNull($items[2]->fresh()->score);
    }

    public function test_invalid_context_and_unconsented_external_requests_are_rejected_before_http(): void
    {
        config(['ai_evaluation.input_price' => '', 'ai_evaluation.output_price' => '']);
        $input = ['case_identifier' => str_repeat('a', 64), 'question' => str_repeat('evidence', 2000)];
        $judge = app(AiJudge::class);
        $config = $judge->configuration();
        $this->assertNull($config['input_price']);
        $this->assertNull($config['output_price']);
        try {
            $judge->grade([...$config, 'rubric_hash' => str_repeat('0', 64)], $input, false);
            $this->fail('A resumed campaign must not silently adopt a changed rubric.');
        } catch (AiJudgeException $error) {
            $this->assertSame('judge_protocol_version_changed', $error->getMessage());
        }
        try {
            $judge->grade([...$config, 'external' => true], $input, false);
            $this->fail('An external request requires stored opt-in.');
        } catch (AiJudgeException $error) {
            $this->assertSame('external_opt_in_required', $error->getMessage());
        }
        try {
            $judge->grade([...$config, 'context_window' => 1024], $input, false);
            $this->fail('Evidence must not be silently truncated.');
        } catch (AiJudgeException $error) {
            $this->assertSame('judge_input_exceeds_context', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_agreement_statistics_are_descriptive_and_undefined_values_are_not_zero(): void
    {
        $report = app(AiEvaluationReport::class);
        $this->assertNull($report->agreement([])['exact_agreement']);
        $this->assertNull($report->agreement([])['quadratic_weighted_kappa']);
        $pairs = [
            ['ai' => 0, 'human' => 0, 'ai_facts' => [true], 'human_facts' => [true]],
            ['ai' => 1, 'human' => 2, 'ai_facts' => [true], 'human_facts' => [false]],
            ['ai' => 2, 'human' => 1, 'ai_facts' => [false], 'human_facts' => [true]],
            ['ai' => 2, 'human' => 2, 'ai_facts' => [true], 'human_facts' => [true]],
        ];
        $stats = $report->agreement($pairs);
        $this->assertSame(0.5, $stats['exact_agreement']);
        $this->assertSame(0.5, $stats['mean_absolute_error']);
        $this->assertSame(0.5, $stats['fact_agreement']);
        $this->assertEqualsWithDelta(0.636363636, $stats['quadratic_weighted_kappa'], 0.000001);
    }

    public function test_recovered_inference_answers_are_labeled_and_separated_from_original_protocol_aggregates(): void
    {
        $experiment = $this->experiment();
        $attempt = ThesisExperimentAttempt::query()->firstOrFail();
        $details = $attempt->details();
        $details['execution']['recovery'] = ['version' => 'extended-limits-v1', 'previous_attempt_id' => 0];
        $attempt->forceFill(['payload' => $details])->save();
        $run = app(AiEvaluationWorkflow::class)->start($experiment, $experiment->owner_id);
        $this->fakeJudge();
        foreach ($run->evaluations()->get() as $item) {
            $this->process($item, $run);
        }
        $data = app(AiEvaluationReport::class)->data($run->fresh(), export: true);
        $this->assertSame([0, 0, 9], $data['summary']['ai_only']['score_counts']);
        $this->assertSame([0, 0, 8], $data['summary']['ai_only']['original_protocol_score_counts']);
        $this->assertSame([0, 0, 1], $data['summary']['ai_only']['recovered_score_counts']);
        $this->assertTrue($data['items'][0]['inference_recovery']);
        $this->assertArrayNotHasKey('inference_recovery', $data['items'][0]['input']);
    }
}
