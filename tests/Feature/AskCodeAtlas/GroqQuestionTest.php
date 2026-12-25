<?php

namespace Tests\Feature\AskCodeAtlas;

use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\AskCodeAtlas\GroqPilot;
use App\CodeChunking\BuildRevisionChunks;
use App\Inference\GroqGenerationProvider;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Models\IndexRun;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\RepositoryQuestion;
use App\Models\User;
use App\PhpAnalysis\PhpRevisionAnalyzer;
use App\RepositoryScanning\RepositoryInventoryScanner;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ResearchFixture;
use Tests\RefreshDatabase;
use Tests\TestCase;

final class GroqQuestionTest extends TestCase
{
    use RefreshDatabase, ResearchFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeResearchStorage();
        Queue::fake();
        if (getenv('GROQ_TEST_REDIS') === '1') {
            config(['cache.prefix' => 'test-groq-'.Str::uuid()]);
        } else {
            config(['cache.stores.redis' => ['driver' => 'array', 'serialize' => true]]);
        }
    }

    public function test_pilot_rejects_disabled_keyless_outside_scope_and_unconsented_requests(): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $url = "/projects/{$project->id}/ask";
        $this->actingAs($project->owner);
        $payload = $this->payload($revision);
        $this->assertFalse(config('services.groq.enabled'));
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('provider');
        $this->enable($project);
        $this->postJson($url, array_diff_key($payload, ['external_consent' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('external_consent');
        $this->postJson($url, array_replace($payload, ['consent_version' => 'old-policy']))
            ->assertUnprocessable()->assertJsonValidationErrors('external_consent');
        $this->postJson($url, array_replace($payload, ['provider' => 'ollama']))
            ->assertUnprocessable()->assertJsonValidationErrors('model');
        $this->postJson($url, array_replace($payload, ['provider' => 'other', 'model' => 'unapproved']))
            ->assertUnprocessable()->assertJsonValidationErrors(['provider', 'model']);
        $this->postJson($url, array_replace($payload, ['model' => 'qwen/qwen3.8-27b']))
            ->assertUnprocessable()->assertJsonValidationErrors('model');
        foreach ([
            ['services.groq.key' => ''],
            ['services.groq.key' => 'fake-groq-test-key', 'services.groq.project_ids' => []],
            ['services.groq.project_ids' => [(string) $project->id], 'services.groq.user_ids' => []],
        ] as $change) {
            config($change);
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('provider');
        }
        $this->actingAs(User::factory()->create())->postJson($url, $payload)->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_smart_retrieval_withholds_cloud_transport_even_with_consent(): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $this->enable($project);
        config(['codeatlas.ask.smart_retrieval' => true]);
        Http::preventStrayRequests();
        Http::fake([GroqGenerationProvider::URL => $this->answer()]);
        $url = "/projects/{$project->id}/ask";
        $data = array_replace($this->payload($revision), ['question' => 'How does subscription billing work?', 'retrieval_method' => 'smart']);
        $id = $this->actingAs($project->owner)->postJson($url, $data)->assertAccepted()->json('id');
        $question = RepositoryQuestion::query()->where('public_id', $id)->sole();
        app()->call([new AnswerRepositoryQuestionJob($question->id), 'handle']);
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('retrieval_evidence.status', 'no_evidence')
            ->assertJsonPath('status', 'completed')->assertJsonPath('answer', null);
        Http::assertNothingSent();
    }

    public function test_allow_all_allows_each_owner_to_generate_in_their_own_project_with_consent(): void
    {
        $first = $this->researchFixture()['revision'];
        $second = $this->researchFixture()['revision'];
        $firstUrl = "/projects/{$first->project_id}/ask";
        $this->assertFalse(config('services.groq.allow_all'));
        config([
            'services.groq.allow_all' => true,
            'services.groq.user_ids' => [],
            'services.groq.project_ids' => [],
            'inertia.ssr.enabled' => false,
        ]);
        $this->actingAs($first->project->owner)->postJson($firstUrl, $this->payload($first))
            ->assertUnprocessable()->assertJsonValidationErrors('provider');
        config(['services.groq.enabled' => true, 'services.groq.key' => '']);
        $this->postJson($firstUrl, $this->payload($first))->assertUnprocessable()->assertJsonValidationErrors('provider');
        config(['services.groq.key' => 'fake-groq-test-key']);
        $this->get($firstUrl)->assertInertia(fn (Assert $page) => $page->where('configuration.groq_available', true));
        $this->postJson($firstUrl, array_diff_key($this->payload($first), ['external_consent' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('external_consent');
        $this->actingAs($second->project->owner)->postJson($firstUrl, $this->payload($first))->assertForbidden();
        Queue::assertNothingPushed();

        Http::fake([GroqGenerationProvider::URL => $this->answer()]);
        foreach ([$first, $second] as $revision) {
            $question = $this->enqueue($revision);
            $this->process($question);
            $this->assertSame('completed', $question->fresh()->status);
        }
        Http::assertSentCount(2);
    }

    public function test_catalog_exposes_safe_metadata_and_preview_activation_only_to_pilot(): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        config(['inertia.ssr.enabled' => false]);
        $url = "/projects/{$project->id}/ask";
        $this->actingAs($project->owner)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('configuration.groq_available', false)->has('configuration.models', 3));
        $this->enable($project);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('configuration.groq_available', true)
            ->has('configuration.models', 6)->where('configuration.models.3.native_context', 131072)
            ->where('configuration.models.3.configured_limits.context_window_tokens', 7000)
            ->where('configuration.models.5.preview', true)->where('configuration.models.5.available', false)
            ->missing('configuration.key'));
        config(['services.groq.preview_enabled' => true]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('configuration.models.5.available', true));
    }

    #[DataProvider('revisionModes')]
    public function test_correct_revision_consent_idempotency_and_usage_are_persisted(bool $historical): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        if ($historical) {
            $newer = $this->syntheticRevision($project, 'function differentActiveRevision(): int { return 41; }');
            $this->assertNotSame($revision->id, $newer->id);
        }
        $this->enable($project);
        $payload = $this->payload($revision);
        $url = "/projects/{$project->id}".($historical ? "/revisions/{$revision->id}" : '').'/ask';
        $this->actingAs($project->owner)->postJson($url, $payload)->assertAccepted();
        $this->postJson($url, $payload)->assertAccepted();
        $this->postJson($url, array_replace($payload, ['model' => 'openai/gpt-oss-120b']))->assertConflict();
        $this->postJson($url, array_replace($payload, ['provider' => 'ollama', 'model' => 'qwen2.5-coder:7b']))->assertConflict();
        Queue::assertPushed(AnswerRepositoryQuestionJob::class, 1);
        $question = RepositoryQuestion::query()->sole();
        $this->assertNotNull($question->consented_at);
        $this->assertSame(GroqPilot::CONSENT_VERSION, $question->consent_version);
        $this->assertSame(GroqPilot::PROFILE_VERSION, $question->model_profile_version);
        $this->assertStringNotContainsString('fake-groq-test-key', serialize(new AnswerRepositoryQuestionJob($question->id)));
        $ollama = Cache::store('array')->lock('codeatlas:ollama-inference', 30);
        $this->assertTrue($ollama->get());
        Http::fake(function (Request $request) {
            $this->assertSame(GroqGenerationProvider::URL, $request->url());
            $prompt = $request->data()['messages'][1]['content'];
            $this->assertStringContainsString('answer.php:', $prompt);
            $this->assertStringNotContainsString('differentActiveRevision', $prompt);
            $this->assertFalse(Cache::store('redis')->lock('codeatlas:groq-generation', 30)->get());

            return $this->answer();
        });
        $this->process($question);
        $this->process($question);
        Http::assertSentCount(1);
        $ollama->release();
        $this->getJson("$url/{$question->public_id}")->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('provider', 'groq')
            ->assertJsonPath('model', 'openai/gpt-oss-20b')->assertJsonPath('returned_model', 'openai/gpt-oss-20b')
            ->assertJsonPath('revision', $revision->identifier)->assertJsonPath('answer', 'Final repository answer.')
            ->assertJsonPath('metrics.actual_input_tokens', 123)->assertJsonPath('metrics.actual_total_tokens', 149)
            ->assertJsonMissingPath('consent_version')->assertJsonMissingPath('reasoning')
            ->assertDontSee('fake-groq-test-key')->assertDontSee('private trace');
        $this->assertSame($revision->id, $question->fresh()->source_chunks[0]['revision_id']);
        $this->assertSame('groq', $this->getJson("$url/history")->assertOk()->json('questions.0.provider'));
    }

    public static function revisionModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('historicalRetrievalMethods')]
    public function test_product_retrieval_runs_on_a_historical_revision_with_groq(string $method, int $version): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $this->syntheticRevision($project, 'function differentActiveRevision(): int { return 41; }');
        $this->enable($project);
        config(['codeatlas.ask.keyword_v2' => true, 'codeatlas.ask.smart_retrieval' => true, 'codeatlas.ask.product_chunking_v2' => $method === 'smart']);
        $url = "/projects/{$project->id}/revisions/{$revision->id}/ask";
        $payload = ['retrieval_method' => $method, 'question' => 'answer.php'] + $this->payload($revision);
        $this->actingAs($project->owner)->postJson($url, $payload)->assertAccepted()->assertJsonPath('retrieval_version', $version);

        Http::fake([GroqGenerationProvider::URL => $this->answer()]);
        $question = RepositoryQuestion::query()->sole();
        $this->process($question);
        Http::assertSentCount(1);
        $this->getJson("$url/{$question->public_id}")->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('retrieval_version', $version)
            ->assertJsonPath('retrieval_evidence.status', $method === 'smart' ? 'sufficient' : null)
            ->assertJsonPath('revision', $revision->identifier);
        $source = $question->refresh()->source_chunks[0];
        $this->assertSame($revision->id, $source['revision_id']);
        $this->assertStringStartsWith('keyword v2: ', $source['reason']);
    }

    public static function historicalRetrievalMethods(): array
    {
        return [['keyword', 2], ['smart', 1]];
    }

    #[DataProvider('preflightFailures')]
    public function test_worker_checks_current_authorization_consent_and_prompt(string $scenario, string $expected): void
    {
        $revision = $this->researchFixture()['revision'];
        $project = $revision->project;
        $this->enable($project);
        $payload = $this->payload($revision);
        if ($scenario === 'secret') {
            $revision = $this->syntheticRevision($project, 'function demoCredential(): string { return "gsk_'.str_repeat('A1', 18).'"; }');
            $payload = $this->payload($revision);
        } elseif ($scenario === 'long') {
            $payload['question'] = str_repeat('漢', 3990);
        }
        $this->actingAs($project->owner)->postJson("/projects/{$project->id}/ask", $payload)->assertAccepted();
        $question = RepositoryQuestion::query()->sole();
        match ($scenario) {
            'revoked' => config(['services.groq.project_ids' => []]),
            'disabled' => config(['services.groq.enabled' => false]),
            'moved' => config(['ai.models.openai/gpt-oss-20b.model' => 'another-model']),
            'tampered' => $question->update(['question' => 'A substituted question']),
            default => null,
        };
        $this->process($question);
        Http::assertNothingSent();
        $this->assertSame('failed', $question->fresh()->status);
        $this->assertSame($expected, $question->fresh()->error_code);
    }

    public static function preflightFailures(): array
    {
        return [['revoked', 'unavailable'], ['disabled', 'unavailable'], ['moved', 'model_unavailable'],
            ['tampered', 'consent_required'], ['secret', 'suspected_secret'], ['long', 'context_limit']];
    }

    #[DataProvider('pilotLimits')]
    public function test_reservations_enforce_shared_limits(string $limit, int $value, int $sent): void
    {
        $revision = $this->researchFixture()['revision'];
        $this->enable($revision->project);
        config(['services.groq.'.$limit => $value]);
        Http::fake([GroqGenerationProvider::URL => $this->answer()]);
        $this->process($this->enqueue($revision));
        $blocked = $this->enqueue($revision);
        $this->process($blocked);
        $this->assertSame('quota', $blocked->fresh()->error_code);
        Http::assertSentCount($sent);
    }

    public static function pilotLimits(): array
    {
        return [['user_daily_requests', 1, 1], ['global_daily_requests', 1, 1], ['global_daily_reserved_tokens', 1499, 0]];
    }

    public function test_global_limit_applies_across_different_pilot_users_and_projects(): void
    {
        $first = $this->researchFixture()['revision'];
        $second = $this->researchFixture()['revision'];
        $this->enable($first->project);
        config([
            'services.groq.global_daily_requests' => 1,
            'services.groq.user_ids' => [(string) $first->project->user_id, (string) $second->project->user_id],
            'services.groq.project_ids' => [(string) $first->project_id, (string) $second->project_id],
        ]);
        Http::fake([GroqGenerationProvider::URL => $this->answer()]);
        $this->process($this->enqueue($first));
        $blocked = $this->enqueue($second);
        $this->process($blocked);
        $this->assertSame('quota', $blocked->fresh()->error_code);
        Http::assertSentCount(1);
    }

    public function test_completion_without_final_text_preserves_usage_without_reasoning(): void
    {
        $revision = $this->researchFixture()['revision'];
        $this->enable($revision->project);
        Http::fake([GroqGenerationProvider::URL => Http::response([
            'model' => 'openai/gpt-oss-20b', 'choices' => [['finish_reason' => 'length', 'message' => [
                'role' => 'assistant', 'content' => null, 'reasoning' => 'private trace',
            ]]], 'usage' => ['completion_tokens' => 1500],
        ])]);
        $question = $this->enqueue($revision);
        $this->process($question);
        $this->getJson("/projects/{$revision->project_id}/ask/{$question->public_id}")->assertOk()
            ->assertJsonPath('status', 'incomplete')->assertJsonPath('error_code', 'empty_answer')
            ->assertJsonPath('answer', null)->assertJsonPath('metrics.actual_output_tokens', 1500)
            ->assertJsonPath('metrics.actual_total_tokens', null)->assertDontSee('private trace');
    }

    public function test_busy_lock_and_ambiguous_timeout_never_repeat_external_generation(): void
    {
        $revision = $this->researchFixture()['revision'];
        $this->enable($revision->project);
        config(['services.groq.global_daily_requests' => 1]);
        $blocked = $this->enqueue($revision);
        $lock = Cache::store('redis')->lock('codeatlas:groq-generation', 30);
        $this->assertTrue($lock->get());
        $this->process($blocked);
        $this->assertSame('busy', $blocked->fresh()->error_code);
        Http::assertNothingSent();
        $lock->release();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: sensitive diagnostic');
        });
        $timeout = $this->enqueue($revision);
        $this->process($timeout);
        $this->process($timeout);
        $this->assertSame('incomplete', $timeout->fresh()->status);
        $this->assertSame('timeout', $timeout->fresh()->error_code);
        $this->assertStringNotContainsString('sensitive diagnostic', $timeout->fresh()->safe_error);
        $quota = $this->enqueue($revision);
        $this->process($quota);
        $this->assertSame('quota', $quota->fresh()->error_code);
        $this->assertSame(1, $calls);
    }

    public function test_rate_limit_blocks_new_transport_until_retry_after(): void
    {
        $revision = $this->researchFixture()['revision'];
        $this->enable($revision->project);
        Http::fake([GroqGenerationProvider::URL => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '120'])]);
        $this->process($this->enqueue($revision));
        $next = $this->enqueue($revision);
        $this->process($next);
        $this->assertSame('rate_limit', $next->fresh()->error_code);
        Http::assertSentCount(1);
    }

    private function enqueue(ProjectRevision $revision): RepositoryQuestion
    {
        $payload = $this->payload($revision);
        $project = $revision->project;
        $this->actingAs($project->owner)->postJson("/projects/{$project->id}/ask", $payload)->assertAccepted();

        return RepositoryQuestion::query()->where('idempotency_key', $payload['idempotency_key'])->sole();
    }

    private function process(RepositoryQuestion $question): void
    {
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
    }

    private function enable(Project $project): void
    {
        config(['services.groq.enabled' => true, 'services.groq.key' => 'fake-groq-test-key',
            'services.groq.user_ids' => [(string) $project->user_id], 'services.groq.project_ids' => [(string) $project->id]]);
    }

    private function payload(ProjectRevision $revision): array
    {
        return ['revision_id' => $revision->id, 'model' => 'openai/gpt-oss-20b', 'provider' => 'groq',
            'question' => 'What does this repository return?', 'retrieval_method' => 'baseline', 'idempotency_key' => (string) Str::uuid(),
            'external_consent' => true, 'consent_version' => GroqPilot::CONSENT_VERSION];
    }

    private function answer(): PromiseInterface
    {
        return Http::response(['model' => 'openai/gpt-oss-20b', 'choices' => [['finish_reason' => 'stop', 'message' => [
            'role' => 'assistant', 'content' => 'Final repository answer.', 'reasoning' => 'private trace',
        ]]], 'usage' => ['prompt_tokens' => 123, 'completion_tokens' => 26, 'total_tokens' => 149]]);
    }

    private function syntheticRevision(Project $project, string $code): ProjectRevision
    {
        $disk = Storage::fake('local');
        $disk->put('source/current.php', "<?php\n".$code."\n");
        $source = $project->sources()->create(['name' => 'Different fixture', 'type' => 'local']);
        $snapshot = app(RepositorySnapshotMaterializer::class)->materialize($project, $source, $disk->path('source'));
        app(RepositoryInventoryScanner::class)->scan($snapshot);
        $analysis = app(PhpRevisionAnalyzer::class)->analyze($snapshot->revision, $snapshot->rootPath);
        $run = new IndexRun(['status' => 'completed', 'trigger' => 'manual', 'statistics' => ['php_files_analyzed' => $analysis->filesAnalyzed]]);
        $run->project()->associate($project);
        $snapshot->revision->indexRuns()->save($run);

        return $snapshot->revision;
    }
}
