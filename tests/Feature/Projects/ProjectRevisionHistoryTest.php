<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\RunProjectIndexingStage;
use App\Actions\Projects\ScanProjectRepository;
use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\IndexRun;
use App\Models\IndexRunStep;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\ProjectSource;
use App\Models\RepositoryQuestion;
use App\Models\User;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshDatabase;
use Tests\TestCase;

final class ProjectRevisionHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $this->project = $owner->projects()->create(['name' => 'History', 'slug' => 'history']);
        $this->actingAs($owner);
        Queue::fake();
    }

    private function source(string $type): ProjectSource
    {
        return $this->project->sources()->create(['type' => $type, 'name' => $type]);
    }

    private function revision(ProjectSource $source, array $metadata = []): ProjectRevision
    {
        $revision = new ProjectRevision(['identifier' => 'snapshot:sha256:'.hash('sha256', (string) Str::uuid()), 'metadata' => $metadata]);
        $revision->project()->associate($source->project);

        return $source->revisions()->save($revision);
    }

    private function runFor(ProjectRevision $revision, string $status): IndexRun
    {
        $run = new IndexRun(['status' => $status, 'started_at' => now()->subSeconds(20),
            'completed_at' => now(), 'failure_reason' => 'private-exception-marker', 'statistics' => ['laravel_models' => 4, 'private' => 'secret-marker']]);
        $run->project()->associate($revision->project);

        return $revision->indexRuns()->save($run);
    }

    public function test_history_is_paginated_and_retains_provenance_and_attempts_after_disconnect(): void
    {
        $url = route('projects.revisions.index', $this->project);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('projects/revisions')->has('revisions.data', 0));
        $local = $this->source('local_directory');
        $localRevision = $this->revision($local, ['source_directory' => 'C:\\private-marker\\backend']);
        $upload = $this->source('uploaded_directory');
        $uploadRevision = $this->revision($upload, ['upload' => ['folder' => 'upload-demo']]);
        $github = $this->source('github_repository');
        $first = str_repeat('a', 40);
        $second = str_repeat('b', 40);
        $this->freezeTime();
        for ($i = 0; $i < 10; $i++) {
            $this->revision($github);
        }
        $revision = $this->revision($github, [
            'snapshot' => ['file_count' => 7, 'path' => '/private-marker'],
            'github_imports' => [
                ['sha' => $first, 'branch' => 'main', 'full_name' => 'team/demo', 'imported_at' => now()->subDay()->toISOString()],
                ['sha' => $second, 'branch' => 'main', 'full_name' => 'team/demo', 'imported_at' => now()->toISOString(), 'token' => 'secret-marker'],
            ],
        ]);
        $failed = $this->runFor($revision, 'failed');
        $step = new IndexRunStep(['name' => 'scan', 'status' => 'failed', 'failure_reason' => 'private-exception-marker']);
        $step->project()->associate($this->project);
        $step->revision()->associate($revision);
        $failed->steps()->save($step);
        $success = $this->runFor($revision, 'completed');
        $github->update(['metadata' => ['active' => true, 'revision_id' => $revision->id, 'run_id' => $success->id,
            'full_name' => 'team/demo', 'branch' => 'main', 'sha' => $second, 'token' => 'secret-marker']]);

        $this->get($url)->assertOk()->assertDontSee('private-marker')->assertDontSee('secret-marker')
            ->assertInertia(fn (Assert $page) => $page
                ->has('revisions.data', 12)->where('revisions.data.0.id', $revision->id)
                ->where('revisions.data.0.active', true)->where('revisions.data.0.source_connected', true)
                ->where('revisions.data.0.current_sha', $second)->where('revisions.data.0.source_type', 'github_repository')
                ->where('revisions.data.0.commits.0.sha', $second)->where('revisions.data.0.commits.1.sha', $first)
                ->where('revisions.data.0.file_count', 7)->where('revisions.data.0.statistics.laravel_models', 4)
                ->where('revisions.data.0.latest_attempt.id', $success->id)->where('revisions.data.0.last_success.id', $success->id)
                ->where('revisions.data.11.id', $uploadRevision->id)->where('revisions.data.11.source_name', 'upload-demo'));
        $this->get($url.'?page=2')->assertOk()->assertDontSee('private-marker')
            ->assertInertia(fn (Assert $page) => $page->has('revisions.data', 1)
                ->where('revisions.data.0.id', $localRevision->id)->where('revisions.data.0.source_name', 'backend')
                ->where('revisions.data.0.source_type', 'local_directory')->where('revisions.data.0.source_connected', false));
        $this->getJson(route('projects.revisions.attempts', [$this->project, $revision]))
            ->assertOk()->assertJsonPath('data.0.status', 'completed')->assertJsonPath('data.0.duration_seconds', 20)
            ->assertJsonPath('data.1.stages.0.name', 'scan')->assertJsonPath('data.1.stages.0.status', 'failed')
            ->assertDontSee('private-exception-marker');
        $this->deleteJson('/projects/'.$this->project->id.'/github/source/'.$success->id)->assertNoContent();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('revisions.data.0.source_connected', false)
            ->where('revisions.data.0.active', false)->where('revisions.data.0.current_sha', null)->has('revisions.data.0.commits', 2));
        for ($i = 0; $i < 9; $i++) {
            $latest = $this->runFor($revision, 'failed');
        }
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('revisions.data.0.last_success.id', $success->id)
            ->where('revisions.data.0.latest_attempt.id', $latest->id)
            ->where('revisions.data.0.latest_attempt.status', 'failed'));
        $this->getJson(route('projects.revisions.attempts', [$this->project, $revision, 'page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $failed->id);
        $this->get($url.'?page[]=2')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_authorization_and_incomplete_analysis_never_fall_back_to_another_revision(): void
    {
        $revision = $this->revision($this->source('local_directory'));
        $this->runFor($revision, 'failed');
        $url = route('projects.revisions.show', [$this->project, $revision]);
        $this->revision($revision->source);
        $this->get($url)->assertOk()->assertDontSee('private-exception-marker')
            ->assertInertia(fn (Assert $page) => $page->where('viewedRevision.id', $revision->id)
                ->where('viewedRevision.analysis_available', false)->where('viewedRevision.ask_url', null)
                ->where('overview.revision', null)->has('routes', 0)->has('models', 0));
        $other = $this->project->owner->projects()->create(['name' => 'Other', 'slug' => 'other']);
        foreach (['show', 'attempts', 'ask'] as $route) {
            $this->get(route('projects.revisions.'.$route, [$other, $revision]))->assertNotFound();
        }
        $this->get('/projects/'.$this->project->id.'/revisions/99999999999999999999')->assertNotFound();
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        $this->get(route('projects.revisions.index', $this->project))->assertForbidden();
        $this->get(route('projects.revisions.attempts', [$this->project, $revision]))->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_direct_history_view_and_ask_use_the_selected_snapshot_without_mutating_the_source(): void
    {
        $disk = Storage::fake('repository_snapshots');
        config(['filesystems.disks.repository_snapshots.root' => $disk->path('')]);
        $oldSource = $this->source('uploaded_directory');
        $snapshot = app(RepositorySnapshotMaterializer::class)->materialize(
            $this->project, $oldSource, base_path('tests/Fixtures/Repositories/laravel-orders'),
        );
        $revision = $snapshot->revision;
        $run = app(ScanProjectRepository::class)->createIndexRun($this->project, $snapshot);
        (new IndexProjectRevisionStageJob($revision->id, $run->id, 'scan'))->handle(app(RunProjectIndexingStage::class));
        for ($i = 0; $i < 7; $i++) {
            Queue::pushed(IndexProjectRevisionStageJob::class)->values()[$i]->handle(app(RunProjectIndexingStage::class));
        }

        $live = $this->source('github_repository');
        $active = $this->revision($live);
        $activeRun = $this->runFor($active, 'completed');
        $sha = str_repeat('6', 40);
        $metadata = ['active' => true, 'revision_id' => $active->id, 'run_id' => $activeRun->id,
            'full_name' => 'team/current', 'sha' => $sha, 'branch' => 'main'];
        $live->update(['metadata' => $metadata]);
        $this->project->profile()->update(['metadata' => ['project_revision_id' => $active->id], 'summary' => 'CURRENT PROFILE']);
        Queue::fake();
        $url = route('projects.revisions.show', [$this->project, $revision]);
        $ask = route('projects.revisions.ask', [$this->project, $revision]);
        for ($i = 0; $i < 2; $i++) {
            $this->get($url)->assertOk()->assertDontSee('CURRENT PROFILE')
                ->assertInertia(fn (Assert $page) => $page->where('viewedRevision.id', $revision->id)
                    ->where('viewedRevision.active', false)->where('viewedRevision.ask_url', $ask)
                    ->where('overview.revision.id', $revision->id)->where('overview.revision.commit_hash', null)
                    ->where('overview.profile', null)->where('routes.0.name', 'orders.index')
                    ->has('models')->has('database.tables')->where('project.source', null)->missing('github'));
        }
        Queue::assertNothingPushed();
        $this->get($ask)->assertOk()->assertInertia(fn (Assert $page) => $page->where('viewedRevision.id', $revision->id)->where('viewedRevision.ask_available', true));
        $this->getJson(route('projects.revisions.ask.history', [$this->project, $revision]))
            ->assertOk()->assertJsonCount(1, 'revisions')->assertJsonPath('revisions.0.id', $revision->id);

        $body = ['revision_id' => $revision->id, 'question' => 'Which route lists orders?', 'model' => 'qwen2.5-coder:1.5b',
            'idempotency_key' => (string) Str::uuid()];
        $this->postJson($ask, ['revision_id' => $active->id] + $body)->assertNotFound();
        $questionId = $this->postJson($ask, $body)->assertAccepted()->json('id');
        $question = RepositoryQuestion::where('public_id', $questionId)->sole();
        $this->assertSame($revision->id, $question->project_revision_id);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']]),
            '*/api/generate' => Http::response(['model' => 'qwen2.5-coder:1.5b', 'done' => true, 'done_reason' => 'stop', 'response' => 'GET /orders.']),
        ]);
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
        $this->getJson($ask.'/'.$questionId)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('revision', $revision->identifier);
        $this->assertContains('routes/web.php', array_column($question->refresh()->source_chunks, 'path'));
        $this->assertSame($active->id, $this->project->pinnedRevisionId());
        $this->assertEquals($metadata, $live->refresh()->metadata);
        $this->assertDatabaseCount('project_revisions', 2);
        $this->assertDatabaseCount('index_runs', 2);

        $disk->deleteDirectory('projects/'.$this->project->id.'/revisions/'.$revision->id);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('viewedRevision.analysis_available', true)
            ->where('viewedRevision.snapshot_available', false)->where('viewedRevision.ask_url', null)->where('routes.0.name', 'orders.index'));
        $this->postJson($ask, ['idempotency_key' => (string) Str::uuid()] + $body)->assertUnprocessable();
    }
}
