<?php

namespace Tests\Feature\AskCodeAtlas;

use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\Inference\OllamaInference;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Models\CodeChunk;
use App\Models\ProjectRevision;
use App\Models\RepositoryQuestion;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ResearchFixture;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RepositoryQuestionTest extends TestCase
{
    use RefreshDatabase, ResearchFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeResearchStorage();
        config(['thesis' => require base_path('config/thesis.php'), 'services.ollama.url' => 'http://ollama.test:11434']);
    }

    public function test_authenticated_owner_can_queue_and_reopen_a_private_answer_with_source_metrics(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $owner = $project->owner;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);

        $response = $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', $payload)
            ->assertAccepted()->assertJsonPath('status', 'queued');
        $question = RepositoryQuestion::query()->firstOrFail();
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, fn (AnswerRepositoryQuestionJob $job): bool => $job->questionId === $question->id);
        $this->assertStringNotContainsString($payload['question'], (string) DB::table('repository_questions')->where('id', $question->id)->value('question'));
        CodeChunk::query()->where('project_revision_id', $fixture['revision']->id)->delete();

        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/show')
            ? Http::response(['template' => '{{ .Prompt }}', 'system' => '', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']])
            : Http::response(['model' => 'qwen2.5-coder:7b', 'done' => true, 'done_reason' => 'stop', 'response' => 'A generated answer.',
                'prompt_eval_count' => 123, 'eval_count' => 25, 'total_duration' => 456000000, 'load_duration' => 100,
                'prompt_eval_duration' => 200, 'eval_duration' => 300]));

        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));

        $this->actingAs($owner)->getJson('/projects/'.$project->id.'/ask/'.$question->public_id)
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('answer', 'A generated answer.')
            ->assertJsonPath('retrieval_method', 'baseline')
            ->assertJsonPath('metrics.actual_input_tokens', 123)->assertJsonPath('metrics.actual_output_tokens', 25)
            ->assertJsonPath('metrics.inference_duration_ns', 456000000)
            ->assertJsonMissingPath('prompt')->assertJsonMissingPath('source_context');
        $stored = $question->fresh();
        $this->assertSame('completed', $stored->status);
        $this->assertNotEmpty($stored->source_context);
        $this->assertNotEmpty($stored->source_chunks);
        $this->assertStringNotContainsString(Storage::disk('repository_snapshots')->path(''), json_encode($stored->source_context));
        $this->assertStringNotContainsString('A generated answer.', (string) DB::table('repository_questions')->where('id', $stored->id)->value('answer'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/generate')
            && $request->data()['model'] === 'qwen2.5-coder:7b'
            && str_contains($request->data()['prompt'], $payload['question']));
    }

    public function test_project_revision_validation_and_ownership_prevent_foreign_access(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $other = User::factory()->create();

        $this->postJson('/projects/'.$project->id.'/ask', $this->payload($fixture['revision']->id))->assertUnauthorized();
        $this->actingAs($other)->postJson('/projects/'.$project->id.'/ask', $this->payload($fixture['revision']->id))->assertForbidden();
        $foreign = $this->researchFixture($other->projects()->create(['name' => 'Other project', 'slug' => 'other-project']));
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $this->payload($foreign['revision']->id))->assertUnprocessable();
        $this->actingAs($project->owner)->getJson('/projects/'.$project->id.'/ask/'.$this->foreignQuestion($other, $foreign['revision'])->public_id)->assertNotFound();
    }

    public function test_questions_models_and_methods_share_revision_preparation_but_not_inference(): void
    {
        $fixture = $this->researchFixture();
        $revision = $fixture['revision']->fresh();
        $project = $revision->project;
        $metadata = $revision->metadata;
        unset($metadata['chunk_preparation']);
        $revision->update(['metadata' => $metadata]);
        CodeChunk::query()->where('project_revision_id', $revision->id)->delete();
        Queue::fake();
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/show')
            ? Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']])
            : Http::response(['model' => $request->data()['model'], 'done' => true, 'done_reason' => 'stop', 'response' => 'Independent generated answer.']));
        $answers = [];
        foreach ([
            ['What integer does answer() return?', 'qwen2.5-coder:1.5b', 'keyword'],
            ['Which function returns an integer?', 'qwen2.5-coder:7b', 'baseline'],
            ['Where is answer defined?', 'qwen2.5-coder:14b', 'structure_aware'],
            ['What integer does answer() return?', 'qwen2.5-coder:1.5b', 'keyword'],
        ] as $index => [$text, $model, $method]) {
            $response = $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [
                ...$this->payload($revision->id), 'question' => $text, 'model' => $model, 'retrieval_method' => $method,
            ])->assertAccepted();
            $question = RepositoryQuestion::query()->where('public_id', $response->json('id'))->sole();
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
                $queries = array_column(DB::getQueryLog(), 'query');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $answers[] = $question->fresh();
            $this->assertSame('completed', $answers[$index]->status);
            $generationQueries = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "code_symbols"')
                && str_contains($sql, '"code_file_id" ='));
            $this->assertCount($index === 0 ? 1 : 0, $generationQueries);
            if ($index > 0) {
                $this->assertCount(0, array_filter($queries, fn (string $sql): bool => preg_match('/^(insert into|update|delete from) "code_chunks"/', $sql) === 1));
            }
            Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/generate')
                && $request->data()['model'] === $model && str_contains($request->data()['prompt'], $text));
        }
        $this->assertSame($answers[0]->source_chunks, $answers[3]->source_chunks);
        $this->assertSame($answers[0]->source_context, $answers[3]->source_context);
        $this->assertSame($answers[0]->prompt_sha256, $answers[3]->prompt_sha256);
        $this->assertNotSame($answers[0]->prompt_sha256, $answers[1]->prompt_sha256);
        $this->assertCount(4, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/generate')));
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 4);
    }

    public function test_tampered_prepared_snapshot_fails_before_any_inference_request(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $response = $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $this->payload($fixture['revision']->id))
            ->assertAccepted();
        $question = RepositoryQuestion::query()->where('public_id', $response->json('id'))->sole();
        file_put_contents($fixture['root'].'/answer.php', '<?php echo "tampered";');

        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));

        $this->assertSame('failed', $question->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_repeated_idempotency_key_is_reused_but_cannot_change_selected_configuration(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $owner = $project->owner;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', $payload)->assertAccepted();
        $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', $payload)->assertAccepted();
        $this->assertSame(1, RepositoryQuestion::query()->count());
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);

        $payload['model'] = 'qwen2.5-coder:14b';
        $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', $payload)->assertStatus(409);
        $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', [...$payload, 'idempotency_key' => (string) Str::uuid(), 'retrieval_method' => 'vector'])
            ->assertUnprocessable();
    }

    public function test_omitted_retrieval_method_uses_the_product_default(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        unset($payload['retrieval_method']);

        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $payload)
            ->assertAccepted()->assertJsonPath('retrieval_method', 'keyword');

        $this->assertSame('keyword', RepositoryQuestion::query()->sole()->retrieval_method);
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        Http::assertNothingSent();
    }

    #[DataProvider('supportedRetrievalMethods')]
    public function test_explicit_supported_retrieval_methods_are_preserved(string $method): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();

        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [
            ...$this->payload($fixture['revision']->id), 'retrieval_method' => $method,
        ])->assertAccepted()->assertJsonPath('retrieval_method', $method);

        $this->assertSame($method, RepositoryQuestion::query()->sole()->retrieval_method);
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function supportedRetrievalMethods(): array
    {
        return [
            'baseline' => ['baseline'],
            'keyword' => ['keyword'],
            'structure aware' => ['structure_aware'],
        ];
    }

    #[DataProvider('invalidRetrievalMethods')]
    public function test_explicit_invalid_retrieval_methods_are_rejected(?string $method): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();

        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [
            ...$this->payload($fixture['revision']->id), 'retrieval_method' => $method,
        ])->assertUnprocessable()->assertJsonValidationErrors('retrieval_method');

        $this->assertDatabaseCount('repository_questions', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** @return array<string, array{?string}> */
    public static function invalidRetrievalMethods(): array
    {
        return [
            'unsupported' => ['vector'],
            'null' => [null],
            'blank' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[DataProvider('defaultRequestOrders')]
    public function test_omitted_and_explicit_default_methods_share_idempotency_semantics(bool $explicitFirst): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $explicit = [...$this->payload($fixture['revision']->id), 'retrieval_method' => 'keyword'];
        $omitted = $explicit;
        unset($omitted['retrieval_method']);
        [$first, $retry] = $explicitFirst ? [$explicit, $omitted] : [$omitted, $explicit];

        $response = $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $first)
            ->assertAccepted()->assertJsonPath('retrieval_method', 'keyword');
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $retry)
            ->assertAccepted()->assertJsonPath('id', $response->json('id'))->assertJsonPath('retrieval_method', 'keyword');
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [...$explicit, 'retrieval_method' => 'baseline'])
            ->assertConflict();

        $this->assertDatabaseCount('repository_questions', 1);
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        Http::assertNothingSent();
    }

    /** @return array<string, array{bool}> */
    public static function defaultRequestOrders(): array
    {
        return ['omitted first' => [false], 'explicit first' => [true]];
    }

    public function test_configured_product_default_is_used_by_the_page_and_new_requests(): void
    {
        config(['codeatlas.ask.default_retrieval_method' => 'structure_aware', 'inertia.ssr.enabled' => false]);
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        unset($payload['retrieval_method']);

        $this->actingAs($project->owner)->get('/projects/'.$project->id.'/ask')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('configuration.default_retrieval_method', 'structure_aware'));
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $payload)
            ->assertAccepted()->assertJsonPath('retrieval_method', 'structure_aware');

        $this->assertSame('structure_aware', RepositoryQuestion::query()->sole()->retrieval_method);
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        Http::assertNothingSent();
    }

    public function test_unsupported_product_default_cannot_queue_a_question(): void
    {
        config(['codeatlas.ask.default_retrieval_method' => 'vector']);
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        unset($payload['retrieval_method']);

        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('retrieval_method');

        $this->assertDatabaseCount('repository_questions', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_ask_page_rejects_an_unsupported_product_default(): void
    {
        config(['codeatlas.ask.default_retrieval_method' => 'vector']);
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The Ask CodeAtlas default retrieval method must be supported.');

        $this->actingAs($project->owner)->get('/projects/'.$project->id.'/ask');
    }

    public function test_model_question_length_and_retrieval_method_are_validated_server_side(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $payload = $this->payload($fixture['revision']->id);
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [...$payload, 'model' => 'qwen2.5-coder:32b'])
            ->assertUnprocessable()->assertJsonValidationErrors('model');
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', [...$payload, 'question' => str_repeat('x', 4001)])
            ->assertUnprocessable()->assertJsonValidationErrors('question');
    }

    public function test_truncated_model_response_is_saved_as_incomplete_not_successful(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        $this->actingAs($project->owner)->postJson('/projects/'.$project->id.'/ask', $payload)->assertAccepted();
        $question = RepositoryQuestion::query()->firstOrFail();
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/show')
            ? Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']])
            : Http::response(['model' => $payload['model'], 'done' => true, 'done_reason' => 'length', 'response' => 'Partial answer.']));

        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));

        $this->actingAs($project->owner)->getJson('/projects/'.$project->id.'/ask/'.$question->public_id)
            ->assertOk()->assertJsonPath('status', 'incomplete')->assertJsonPath('answer', 'Partial answer.')
            ->assertJsonPath('completion.stop_reason', 'length');
    }

    public function test_history_lists_only_indexed_owned_revisions_and_question_metadata(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;

        $this->actingAs($project->owner)->getJson('/projects/'.$project->id.'/ask/history')
            ->assertOk()->assertJsonPath('revisions.0.id', $fixture['revision']->id)->assertJsonPath('questions', []);
    }

    public function test_ask_page_is_project_authorized_and_receives_backend_configuration(): void
    {
        config(['inertia.ssr.enabled' => false, 'thesis.methods' => ['structure_aware', 'baseline', 'keyword']]);
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;

        $this->actingAs($project->owner)->get('/projects/'.$project->id.'/ask')
            ->assertOk()
            ->assertSee('name="csrf-token"', false)
            ->assertInertia(fn (Assert $page) => $page
                ->component('projects/ask/index')
                ->where('project.id', $project->id)
                ->where('configuration.models', fn ($models) => collect($models)->pluck('id')->all() === config('thesis.models'))
                ->where('configuration.default_model', 'qwen2.5-coder:1.5b')
                ->where('configuration.methods', config('thesis.methods'))
                ->where('configuration.default_retrieval_method', 'keyword')
                ->has('endpoints.history')
                ->has('endpoints.store')
                ->has('endpoints.detail'));

        $this->actingAs(User::factory()->create())->get('/projects/'.$project->id.'/ask')->assertForbidden();
    }

    public function test_ollama_unavailable_is_saved_as_a_safe_failure(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $owner = $project->owner;
        Queue::fake();
        $payload = $this->payload($fixture['revision']->id);
        $this->actingAs($owner)->postJson('/projects/'.$project->id.'/ask', $payload)->assertAccepted();
        $question = RepositoryQuestion::query()->firstOrFail();
        Http::fake(['*/api/show' => fn () => throw new ConnectionException('private endpoint secret')]);

        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));

        $this->assertSame('failed', $question->fresh()->status);
        $this->assertStringNotContainsString('secret', $question->fresh()->safe_error);
        $this->assertSame('Ollama is unavailable or the inference request timed out.', $question->fresh()->safe_error);
    }

    public function test_ask_and_research_share_one_expiring_ollama_lock(): void
    {
        $fixture = $this->researchFixture();
        config(['services.ollama.lock_store' => 'array', 'services.ollama.lock_wait_seconds' => 1,
            'thesis.inference.timeout_seconds' => 1]);
        $lock = Cache::store('array')->lock('codeatlas:ollama-inference', 61);
        $this->assertTrue($lock->get());
        $this->expectException(LockTimeoutException::class);

        app(OllamaInference::class)->ask($fixture['revision']->id, 'What does this repository do?', 'baseline', 'qwen2.5-coder:7b');
    }

    public function test_stale_background_execution_is_recovered_without_replaying_inference(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $question = RepositoryQuestion::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $project->user_id, 'project_id' => $project->id,
            'project_revision_id' => $fixture['revision']->id, 'revision_fingerprint' => $fixture['row']['revision_fingerprint'],
            'question' => 'This worker stopped.', 'requested_model' => 'qwen2.5-coder:7b', 'retrieval_method' => 'baseline',
            'status' => 'running', 'idempotency_key' => (string) Str::uuid(), 'request_sha256' => str_repeat('c', 64),
            'heartbeat_at' => now()->subHours(2), 'started_at' => now()->subHours(2),
        ]);

        $this->actingAs($project->owner)->getJson('/projects/'.$project->id.'/ask/'.$question->public_id)
            ->assertOk()->assertJsonPath('status', 'incomplete')->assertJsonPath('safe_error',
                'Processing stopped before a result was saved. Submit the question again to retry.');
        $this->assertSame('incomplete', $question->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_stale_queued_question_reports_a_missing_worker_without_duplicate_dispatch(): void
    {
        $fixture = $this->researchFixture();
        $project = $fixture['revision']->project;
        $question = RepositoryQuestion::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $project->user_id, 'project_id' => $project->id,
            'project_revision_id' => $fixture['revision']->id, 'revision_fingerprint' => $fixture['row']['revision_fingerprint'],
            'question' => 'This request was never claimed.', 'requested_model' => 'qwen2.5-coder:7b', 'retrieval_method' => 'baseline',
            'status' => 'queued', 'idempotency_key' => (string) Str::uuid(), 'request_sha256' => str_repeat('d', 64),
            'queued_at' => now()->subHours(2), 'heartbeat_at' => now()->subHours(2),
        ]);

        $this->actingAs($project->owner)->getJson('/projects/'.$project->id.'/ask/'.$question->public_id)
            ->assertOk()->assertJsonPath('status', 'incomplete')->assertJsonPath('safe_error',
                'No worker claimed this request. Check the ask queue and submit again.');
        $this->assertSame('incomplete', $question->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_catalog_and_legacy_queued_ask_do_not_depend_on_the_thesis_model_allowlist(): void
    {
        $fixture = $this->researchFixture();
        $revision = $fixture['revision'];
        $project = $revision->project;
        $payload = $this->payload($revision->id);
        Queue::fake();
        config([
            'thesis.models' => ['research-only'],
            'codeatlas.ask.keyword_v2' => true,
            'thesis.context_window_tokens' => 4096,
            'thesis.context_token_budget' => 1024,
            'thesis.max_output_tokens' => 64,
            'services.ollama.lock_store' => 'array',
            'services.ollama.interactive_lock_wait_seconds' => 1,
        ]);

        $this->actingAs($project->owner)->get('/projects/'.$project->id.'/ask')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('configuration.models', fn ($models) => collect($models)->pluck('id')->all() === [
                    'qwen2.5-coder:1.5b', 'qwen2.5-coder:7b', 'qwen2.5-coder:14b',
                ])->where('configuration.default_model', 'qwen2.5-coder:1.5b')
                ->where('configuration.models.1.provider', 'ollama')
                ->where('configuration.models.1.configured_limits', [
                    'context_window_tokens' => 4096, 'source_context_tokens' => 1024, 'max_output_tokens' => 64,
                ])->missing('configuration.models.1.url'));
        $this->postJson('/projects/'.$project->id.'/ask', ['model' => 'research-only'] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('model');

        // A pre-upgrade row has the original model ID and original idempotency digest.
        config(['codeatlas.ask.product_chunking_v2' => true]);
        $legacy = RepositoryQuestion::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $project->user_id, 'project_id' => $project->id,
            'project_revision_id' => $revision->id, 'revision_fingerprint' => $fixture['row']['revision_fingerprint'],
            'question' => $payload['question'], 'requested_model' => $payload['model'], 'retrieval_method' => $payload['retrieval_method'],
            'status' => 'queued', 'idempotency_key' => $payload['idempotency_key'],
            'request_sha256' => hash_hmac('sha256', json_encode([
                'revision_id' => $revision->id, 'question' => $payload['question'],
                'model' => $payload['model'], 'retrieval_method' => $payload['retrieval_method'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key')),
        ]);
        $this->postJson('/projects/'.$project->id.'/ask', $payload)->assertAccepted()->assertJsonPath('id', $legacy->public_id);
        Queue::assertNothingPushed();

        $serialized = serialize(new AnswerRepositoryQuestionJob($legacy->id));
        $job = unserialize($serialized, ['allowed_classes' => [AnswerRepositoryQuestionJob::class]])->withFakeQueueInteractions();
        $lock = Cache::store('array')->lock('codeatlas:ollama-inference', 60);
        $this->assertTrue($lock->get());
        try {
            app()->call([$job, 'handle']);
            $job->assertReleased(30);
            $this->assertSame('queued', $legacy->refresh()->status);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192]]),
            '*/api/generate' => Http::response(['model' => $payload['model'], 'done' => true, 'done_reason' => 'stop', 'response' => 'Legacy answer.']),
        ]);
        app()->call([$job, 'handle']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/generate')
            && $request['options']['num_ctx'] === 4096 && $request['options']['num_predict'] === 64);
        $this->getJson('/projects/'.$project->id.'/ask/'.$legacy->public_id)->assertOk()
            ->assertJsonPath('model', $payload['model'])->assertJsonPath('answer', 'Legacy answer.')
            ->assertJsonPath('retrieval_version', 1)->assertJsonPath('chunking_profile', 'php-lines-v1')
            ->assertJsonPath('status', 'completed')->assertJsonPath('metrics.actual_input_tokens', null);
    }

    public function test_retrieval_and_chunking_are_pinned_when_flags_change_before_processing_or_replay(): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $url = "/projects/{$project->id}/ask";
        $this->actingAs($project->owner);
        Queue::fake();
        config(['services.ollama.lock_store' => 'array', 'codeatlas.ask.keyword_v2' => false, 'codeatlas.ask.product_chunking_v2' => false]);
        $payload = ['retrieval_method' => 'keyword', 'question' => 'answer.php'] + $this->payload($revision->id);
        $v1 = $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('retrieval_version', 1)
            ->assertJsonPath('chunking_profile', 'php-lines-v1')->json('id');

        config(['codeatlas.ask.keyword_v2' => true, 'codeatlas.ask.product_chunking_v2' => true]);
        $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('id', $v1)->assertJsonPath('chunking_profile', 'php-lines-v1');
        $second = ['idempotency_key' => (string) Str::uuid()] + $payload;
        $v2 = $this->postJson($url, $second)->assertAccepted()->assertJsonPath('retrieval_version', 2)
            ->assertJsonPath('chunking_profile', 'product-source-v2')->json('id');
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 2);

        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192]]),
            '*/api/generate' => Http::response(['model' => $payload['model'], 'done' => true, 'done_reason' => 'stop', 'response' => 'Answer.']),
        ]);
        $first = RepositoryQuestion::query()->where('public_id', $v1)->sole();
        app()->call([new AnswerRepositoryQuestionJob($first->id), 'handle']);
        $this->assertStringStartsWith('keyword: ', $first->refresh()->source_chunks[0]['reason']);

        $this->assertArrayNotHasKey('product_chunk_preparation', $revision->refresh()->metadata);
        config(['codeatlas.ask.keyword_v2' => false, 'codeatlas.ask.product_chunking_v2' => false]);
        $this->postJson($url, $second)->assertAccepted()->assertJsonPath('id', $v2)->assertJsonPath('retrieval_version', 2);
        $latest = RepositoryQuestion::query()->where('public_id', $v2)->sole();
        app()->call([new AnswerRepositoryQuestionJob($latest->id), 'handle']);
        $this->assertStringStartsWith('keyword v2: ', $latest->refresh()->source_chunks[0]['reason']);
        $this->assertArrayHasKey('product_chunk_preparation', $revision->refresh()->metadata);
        $this->assertNotSame($first->source_chunks[0]['chunk_id'], $latest->source_chunks[0]['chunk_id']);
        $this->getJson("$url/$v2")->assertOk()->assertJsonPath('retrieval_version', 2)->assertJsonPath('chunking_profile', 'product-source-v2');
    }

    public function test_smart_retrieval_withholds_unsupported_workflows_and_preserves_pinned_replays(): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $url = "/projects/{$project->id}/ask";
        $this->actingAs($project->owner);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();
        $payload = ['retrieval_method' => 'smart', 'question' => 'How are orders processed?'] + $this->payload($revision->id);
        config(['codeatlas.ask.smart_retrieval' => false]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('retrieval_method');
        config(['codeatlas.ask.smart_retrieval' => true]);
        $id = $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('retrieval_version', 1)->json('id');
        config(['codeatlas.ask.smart_retrieval' => false]);
        $this->postJson($url, $payload)->assertAccepted()->assertJsonPath('id', $id);
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        $question = RepositoryQuestion::query()->where('public_id', $id)->sole();
        app()->call([new AnswerRepositoryQuestionJob($question->id), 'handle']);
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('answer', null)
            ->assertJsonPath('retrieval_evidence.status', 'no_evidence')->assertJsonPath('sources', [])
            ->assertJsonPath('metrics.estimated_prompt_tokens', null);
        Http::assertNothingSent();
        $this->assertNull($question->refresh()->prompt_sha256);
        $this->assertStringNotContainsString('no_evidence', (string) $question->getRawOriginal('retrieval_evidence'));
    }

    /** @return array<string, mixed> */
    private function payload(int $revisionId): array
    {
        return ['revision_id' => $revisionId, 'question' => 'What does this repository do?', 'model' => 'qwen2.5-coder:7b',
            'retrieval_method' => 'baseline', 'idempotency_key' => (string) Str::uuid()];
    }

    private function foreignQuestion(User $user, ProjectRevision $revision): RepositoryQuestion
    {
        return RepositoryQuestion::query()->create([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'project_id' => $revision->project_id,
            'project_revision_id' => $revision->id, 'revision_fingerprint' => str_repeat('a', 64), 'question' => 'foreign',
            'requested_model' => 'qwen2.5-coder:7b', 'retrieval_method' => 'baseline', 'status' => 'queued',
            'idempotency_key' => (string) Str::uuid(), 'request_sha256' => str_repeat('b', 64),
        ]);
    }
}
