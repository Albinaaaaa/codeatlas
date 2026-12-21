<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\RunProjectIndexingStage;
use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\IndexRun;
use App\Models\RepositoryQuestion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RepositoryUploadTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    private array $body;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('repository_uploads');
        config(['filesystems.disks.repository_snapshots.root' => Storage::fake('repository_snapshots')->path(''),
            'codeatlas.local_source_enabled' => false]);
        $this->owner = User::factory()->create();
        $project = $this->owner->projects()->create(['name' => 'Import', 'slug' => 'import']);
        $this->actingAs($this->owner);
        $this->url = "/projects/$project->id/uploads";
        $this->body = ['request_key' => (string) Str::uuid(), 'folder' => 'Sample', 'manifest' => [
            $this->entry('src/One.php', 'one'), $this->entry('README.md', 'two'),
        ]];
    }

    private function entry(string $path, string $bytes): array
    {
        return ['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    private function createUpload(): string
    {
        return $this->url.'/'.$this->postJson($this->url, $this->body)->assertCreated()->json('id');
    }

    private function batch(string $url, array $bytes): TestResponse
    {
        $files = array_map(fn ($value) => UploadedFile::fake()->createWithContent('ignored.txt', $value), $bytes);

        return $this->post($url.'/files', ['files' => $files], ['Accept' => 'application/json']);
    }

    /** @param array<string,string> $files */
    private function ready(array $files): string
    {
        $this->body['request_key'] = (string) Str::uuid();
        $this->body['manifest'] = [];
        foreach ($files as $path => $content) {
            $this->body['manifest'][] = $this->entry($path, $content);
        }
        $url = $this->createUpload();
        $this->batch($url, array_values($files))->assertOk();
        $this->postJson($url.'/complete')->assertOk();

        return $url;
    }

    public function test_publication_indexes_the_captured_revision_and_preserves_ask_evidence(): void
    {
        $files = [];
        foreach (File::allFiles(base_path('tests/Fixtures/Repositories/laravel-orders')) as $file) {
            $files[str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname())] = $file->getContents();
        }
        $url = $this->ready($files);
        $receipt = $this->postJson($url.'/publish')->assertOk()->assertJsonPath('state', 'published')->json();
        $revision = $receipt['project_revision_id'];
        Storage::disk('repository_uploads')->assertMissing(basename($url).'/0');
        $same = $this->ready(array_reverse($files));
        $sameRun = $this->postJson($same.'/publish')->assertOk()->assertJsonPath('project_revision_id', $revision)->json('index_run_id');
        $new = $this->ready(['README.md' => 'new']);
        $latest = $this->postJson($new.'/publish')->assertOk()->assertJsonPath('project_source_id', $receipt['project_source_id'])->json();
        $this->assertNotSame($revision, $latest['project_revision_id']);
        $this->travel(25)->hours();
        $this->artisan('repository-uploads:prune')->assertSuccessful();
        $this->postJson($url.'/publish')->assertExactJson($receipt);
        $this->deleteJson($url)->assertConflict();
        $this->assertDatabaseHas('repository_uploads', ['id' => $latest['id'], 'active' => true]);
        $this->assertDatabaseCount('project_revisions', 2);
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 3);
        $project = $this->owner->projects()->sole();
        $this->deleteJson("/projects/$project->id/sources/uploaded")->assertNoContent();
        $this->assertFalse($project->connectedSources()->exists());
        foreach ([$receipt['index_run_id'], $sameRun] as $runId) {
            for ($i = 0; $i < 8; $i++) {
                $jobs = Queue::pushed(IndexProjectRevisionStageJob::class)->where('indexRunId', $runId)->values();
                $job = $jobs[$i];
                $this->assertSame($revision, $job->revisionId);
                $job->handle(app(RunProjectIndexingStage::class));
                if ($i === 0) {
                    $job->handle(app(RunProjectIndexingStage::class));
                    $this->assertCount(2, Queue::pushed(IndexProjectRevisionStageJob::class)->where('indexRunId', $runId));
                }
            }
        }
        $this->assertDatabaseHas('index_runs', ['id' => $receipt['index_run_id'], 'status' => 'completed']);
        $this->assertDatabaseHas('laravel_routes', ['project_revision_id' => $revision, 'name' => 'orders.index']);
        $this->assertDatabaseHas('laravel_models', ['project_revision_id' => $revision, 'table_name' => 'orders']);
        foreach (['belongsTo', 'hasMany'] as $relation) {
            $this->assertDatabaseHas('laravel_model_relations', ['project_revision_id' => $revision, 'relation_type' => $relation]);
        }
        $this->assertSame(11, DB::table('database_columns')->where('project_revision_id', $revision)->count());
        Http::preventStrayRequests();
        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']]),
            '*/api/generate' => Http::response(['model' => 'qwen2.5-coder:1.5b', 'done' => true, 'done_reason' => 'stop', 'response' => 'GET /orders.']),
        ]);
        $id = $this->postJson(route('projects.ask.store', $project), [
            'revision_id' => $revision, 'question' => 'Which route lists orders?', 'model' => 'qwen2.5-coder:1.5b',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertAccepted()->json('id');
        $question = RepositoryQuestion::where('public_id', $id)->sole();
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
        $question->refresh();
        $this->assertSame('completed', $question->status, (string) $question->safe_error);
        $this->assertContains('routes/web.php', array_column($question->source_chunks, 'path'));
        $this->getJson(route('projects.ask.show', [$project, $id]))->assertOk()->assertJsonPath('selected_chunks', $question->source_chunks);
        for ($i = 0; $i < 4; $i++) {
            $this->body['request_key'] = (string) Str::uuid();
            $this->createUpload();
        }
    }

    public function test_publication_guards_and_recovery(): void
    {
        $url = $this->createUpload();
        $this->postJson($url.'/publish')->assertConflict();
        $this->travel(25)->hours();
        $this->postJson($url.'/publish')->assertGone();
        $url = $this->ready(['src/One.php' => 'one']);
        $other = $this->owner->projects()->create(['name' => 'other', 'slug' => 'other']);
        $this->postJson("/projects/$other->id/uploads/".basename($url).'/publish')->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson($url.'/publish')->assertForbidden();
        auth()->logout();
        $this->postJson($url.'/publish')->assertUnauthorized();
        $this->actingAs($this->owner);
        $slot = basename($url).'/0';
        Storage::disk('repository_uploads')->put($slot, 'bad');
        $this->postJson($url.'/publish')->assertConflict();
        Storage::disk('repository_uploads')->put($slot, 'one');
        config(['codeatlas.repository_scan.max_file_size' => 2]);
        $this->postJson($url.'/publish')->assertUnprocessable();
        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('project_sources', 0);
        config(['codeatlas.repository_scan.max_file_size' => 1024]);
        $queue = Queue::getFacadeRoot();
        Queue::shouldReceive('pushOn')->once()->andThrow(new \RuntimeException('Offline'));
        $this->postJson($url.'/publish')->assertStatus(503);
        $this->assertDatabaseCount('index_runs', 1);
        Queue::swap($queue);
        $this->postJson($url.'/publish')->assertOk();
        $this->postJson($url.'/publish')->assertOk();
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 1);
        $this->assertDatabaseCount('index_runs', 1);
    }

    public function test_failed_index_run_creation_rolls_back_only_the_new_snapshot(): void
    {
        $first = $this->ready(['first.txt' => 'first']);
        $this->postJson($first.'/publish')->assertOk();
        $disk = Storage::disk('repository_snapshots');
        $original = $disk->allFiles();
        $this->assertCount(1, $original);
        $same = $this->ready(['first.txt' => 'first']);
        $changed = $this->ready(['second.txt' => 'second']);
        $fail = true;
        IndexRun::creating(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('Simulated indexing run persistence failure');
            }
        });
        foreach ([$same, $changed] as $url) {
            $this->postJson($url.'/publish')->assertServerError();
            $this->assertSame($original, $disk->allFiles());
            $this->assertSame('first', $disk->get($original[0]));
            $this->getJson($url)->assertJsonPath('state', 'ready');
        }
        $fail = false;
        $this->postJson($changed.'/publish')->assertOk();
        $this->assertDatabaseCount('index_runs', 2);
    }

    public function test_local_and_uploaded_connections_require_explicit_disconnection(): void
    {
        $project = $this->owner->projects()->sole();
        config(['codeatlas.local_source_enabled' => true, 'codeatlas.local_source_root' => base_path('tests/Fixtures/Repositories')]);
        $local = route('projects.sources.local.update', $project);
        $this->putJson($local, ['path' => 'laravel-orders'])->assertRedirect();
        $url = $this->ready(['example.txt' => 'example']);
        $this->postJson($url.'/publish')->assertConflict();
        $this->deleteJson($local)->assertRedirect();
        $this->postJson($url.'/publish')->assertOk();
        $this->putJson($local, ['path' => 'laravel-orders'])->assertUnprocessable();
        $this->deleteJson("/projects/$project->id/sources/uploaded")->assertNoContent();
        $this->putJson($local, ['path' => 'laravel-orders'])->assertRedirect();
        $this->assertDatabaseCount('project_sources', 2);
    }

    public function test_project_page_selects_the_active_uploaded_revision_after_reimport(): void
    {
        $project = $this->owner->projects()->sole();
        $first = $this->postJson($this->ready(['a.php' => 'first']).'/publish')->assertOk()->json();
        $second = $this->postJson($this->ready(['b.php' => 'second']).'/publish')->assertOk()->json();
        $this->assertNotSame($first['project_revision_id'], $second['project_revision_id']);
        $this->body['folder'] = 'Selected folder';
        $last = $this->postJson($this->ready(['a.php' => 'first']).'/publish')->assertOk()->json();
        $this->get(route('projects.show', $project))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('localSourceEnabled', false)->where('uploadOptions.localConflict', false)
            ->where('project.source.type', 'uploaded_directory')->where('project.source.folder', 'Selected folder')
            ->where('project.source.run_id', $last['index_run_id'])->where('project.source.scan.status', 'running')
            ->where('overview.revision.id', $first['project_revision_id']));
    }

    public function test_verified_batches_retries_and_readiness(): void
    {
        config(['codeatlas.local_source_enabled' => false]);
        $url = $this->createUpload();
        $this->postJson($this->url, $this->body)->assertOk()->assertJsonPath('id', (int) basename($url));
        $this->postJson($this->url, array_merge($this->body, ['folder' => 'changed']))->assertConflict();
        foreach (['ONE', 'long'] as $bad) {
            $this->batch($url, ['one', $bad])->assertUnprocessable();
            $this->getJson($url)->assertJsonPath('received', []);
        }
        $this->batch($url, ['one'])->assertOk()->assertJsonPath('received', [0]);
        $this->batch($url, ['one'])->assertOk()->assertJsonPath('received', [0]);
        $this->batch($url, ['ONE'])->assertUnprocessable();
        $this->batch($url, [2 => 'two'])->assertUnprocessable();
        $this->postJson($url.'/complete')->assertConflict();
        $this->batch($url, [1 => 'two'])->assertOk();
        $disk = Storage::disk('repository_uploads');
        $key = basename($url).'/0';
        $this->assertSame('one', $disk->get($key));
        $disk->put($key, 'bad');
        $this->postJson($url.'/complete')->assertConflict();
        $this->getJson($url)->assertJsonPath('state', 'open');
        $disk->put($key, 'one');
        $this->postJson($url.'/complete')->assertOk()->assertJsonPath('state', 'ready');
        $this->postJson($url.'/complete')->assertOk();
        $this->batch($url, ['one'])->assertConflict();
        foreach (['project_sources', 'project_revisions', 'index_runs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Queue::assertNothingPushed();
    }

    public function test_paths_policy_and_manifest_limits(): void
    {
        foreach (['../x', '/root', 'C:/dir', 'a\\b', 'a//b', './x', 'x ', 'a/NUL.txt', '.env.local',
            'src/id.pem', 'a/vendor/foo', 'node_modules/x', 'bootstrap/cache/file', 'SRC/Two.php', 'src', 'src/One.php'] as $path) {
            $body = $this->body;
            $body['manifest'][] = $this->entry($path, '');
            $this->postJson($this->url, $body)->assertUnprocessable();
        }
        $body = $this->body;
        $body['manifest'][0]['size'] = 524289;
        $this->postJson($this->url, $body)->assertUnprocessable();
        $body['manifest'] = array_fill(0, 513, $this->entry('a', ''));
        $this->postJson($this->url, $body)->assertUnprocessable();
        $body['manifest'] = [];
        for ($i = 0; $i < 33; $i++) {
            $body['manifest'][] = array_merge($this->entry("file$i", ''), ['size' => 524288]);
        }
        $this->postJson($this->url, $body)->assertUnprocessable();
        $this->assertDatabaseCount('repository_uploads', 0);
    }

    public function test_batch_limits_and_outstanding_quota(): void
    {
        $bytes = str_repeat('x', 400000);
        $this->body['manifest'] = [$this->entry('A', $bytes), $this->entry('B', $bytes)];
        $url = $this->createUpload();
        $this->batch($url, [$bytes, $bytes])->assertUnprocessable();
        $this->batch($url, array_fill(0, 9, 'x'))->assertUnprocessable();
        $this->getJson($url)->assertJsonPath('received', []);
        for ($i = 0; $i < 3; $i++) {
            $this->body['request_key'] = (string) Str::uuid();
            $this->createUpload();
        }
        $this->body['request_key'] = (string) Str::uuid();
        $this->postJson($this->url, $this->body)->assertTooManyRequests();
    }

    public function test_owner_and_project_scope(): void
    {
        $url = $this->createUpload();
        $other = $this->owner->projects()->create(['name' => 'Other', 'slug' => 'other']);
        $this->getJson("/projects/$other->id/uploads/".basename($url))->assertNotFound();
        $this->actingAs(User::factory()->create());
        $this->postJson($this->url, $this->body)->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->batch($url, ['one'])->assertForbidden();
        $this->postJson($url.'/complete')->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        auth()->logout();
        $this->postJson($this->url, $this->body)->assertUnauthorized();
    }

    public function test_cancel_and_expiry_only_remove_the_selected_staging(): void
    {
        $old = $this->createUpload();
        $this->batch($old, ['one'])->assertOk();
        $this->travel(25)->hours();
        $this->getJson($old)->assertGone();
        $this->batch($old, ['one'])->assertGone();
        $this->body['request_key'] = (string) Str::uuid();
        $new = $this->createUpload();
        $this->batch($new, ['one'])->assertOk();
        $disk = Storage::disk('repository_uploads');
        $snapshot = Storage::fake('repository_snapshots');
        $snapshot->put(basename($old).'/0', 'published');
        $this->artisan('repository-uploads:prune')->assertSuccessful();
        $disk->assertMissing(basename($old).'/0');
        $disk->assertExists(basename($new).'/0');
        $this->deleteJson($new)->assertNoContent();
        $this->getJson($new)->assertNotFound();
        $disk->assertMissing(basename($new).'/0');
        $snapshot->assertExists(basename($old).'/0');
    }

    public function test_retry_rebuilds_partial_uploaded_analysis_and_answers_from_the_same_revision(): void
    {
        $files = [];
        foreach (File::allFiles(base_path('tests/Fixtures/Repositories/laravel-orders')) as $file) {
            $files[str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname())] = $file->getContents();
        }
        $url = $this->ready($files);
        $receipt = $this->postJson($url.'/publish')->assertOk()->json();
        $project = $this->owner->projects()->sole();
        $revision = $receipt['project_revision_id'];
        $old = $receipt['index_run_id'];
        $first = Queue::pushed(IndexProjectRevisionStageJob::class)->sole();
        $first->handle(app(RunProjectIndexingStage::class));
        $partial = DB::table('code_files')->where('project_revision_id', $revision)->where('path', 'routes/web.php');
        $this->assertTrue($partial->exists());
        $partial->update(['content_hash' => str_repeat('0', 64)]);
        Queue::pushed(IndexProjectRevisionStageJob::class)->last()->failed();

        $endpoint = route('projects.indexing.retry', $project);
        $body = ['revision_id' => $revision, 'run_id' => $old];
        $this->actingAs(User::factory()->create())->postJson($endpoint, $body)->assertForbidden();
        $this->actingAs($this->owner)->postJson($endpoint, ['revision_id' => $revision + 1] + $body)
            ->assertConflict()->assertJsonPath('state', 'inactive');
        $snapshot = $project->revisions()->sole()->metadata['snapshot']['path'];
        $disk = Storage::disk('repository_snapshots');
        $original = $disk->get($snapshot.'/routes/web.php');
        $disk->put($snapshot.'/routes/web.php', 'changed');
        $this->postJson($endpoint, $body)->assertUnprocessable()->assertJsonPath('state', 'unavailable');
        $disk->delete($snapshot.'/routes/web.php');
        $this->postJson($endpoint, $body)->assertUnprocessable()->assertJsonPath('state', 'unavailable');
        $disk->put($snapshot.'/routes/web.php', $original);
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 2);
        $this->postJson($endpoint, $body)->assertAccepted();
        $run = $project->activeIndexRun()->id;
        $this->postJson($endpoint, $body)->assertConflict()->assertJsonPath('state', 'running');
        for ($i = 0; $i < 8; $i++) {
            Queue::pushed(IndexProjectRevisionStageJob::class)->where('indexRunId', $run)->values()[$i]->handle(app(RunProjectIndexingStage::class));
        }
        $this->assertSame(hash('sha256', $original), $partial->value('content_hash'));
        $this->assertDatabaseHas('index_runs', ['id' => $old, 'status' => 'failed']);
        $this->assertDatabaseHas('index_runs', ['id' => $run, 'status' => 'completed', 'project_revision_id' => $revision]);
        $this->assertDatabaseCount('project_revisions', 1);
        $this->assertDatabaseCount('repository_uploads', 1);
        $this->assertDatabaseHas('laravel_routes', ['project_revision_id' => $revision, 'name' => 'orders.index']);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']]),
            '*/api/generate' => Http::response(['model' => 'qwen2.5-coder:1.5b', 'done' => true, 'done_reason' => 'stop', 'response' => 'GET /orders.']),
        ]);
        $id = $this->postJson(route('projects.ask.store', $project), [
            'revision_id' => $revision, 'question' => 'Which route lists orders?', 'model' => 'qwen2.5-coder:1.5b', 'idempotency_key' => (string) Str::uuid(),
        ])->assertAccepted()->json('id');
        $question = RepositoryQuestion::where('public_id', $id)->sole();
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
        $this->assertSame('completed', $question->refresh()->status);
        $this->assertContains('routes/web.php', array_column($question->source_chunks, 'path'));
    }

    public function test_retry_returns_an_error_if_the_queue_rejects_the_job(): void
    {
        $url = $this->ready(['README.md' => 'Content']);
        $receipt = $this->postJson($url.'/publish')->assertOk()->json();
        $project = $this->owner->projects()->sole();
        Queue::pushed(IndexProjectRevisionStageJob::class)->sole()->failed();
        Queue::shouldReceive('pushOn')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        $this->postJson(route('projects.indexing.retry', $project), [
            'revision_id' => $receipt['project_revision_id'], 'run_id' => $receipt['index_run_id'],
        ])->assertStatus(503)->assertJsonPath('state', 'dispatch_failed');
        $run = $project->activeIndexRun();
        $this->assertSame('failed', $run->status);
        $this->assertSame('failed', $run->steps()->where('name', 'scan')->sole()->status);
        $this->assertDatabaseCount('index_runs', 2);
        $this->assertDatabaseCount('project_revisions', 1);
    }
}
