<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\ScanProjectRepository;
use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\ContextBuilding\BuildContext;
use App\Enums\ProjectSourceType;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Jobs\ScanProjectRepositoryJob;
use App\Models\CodeChunk;
use App\Models\LocalProjectSource;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\ProjectSource;
use App\Models\RepositoryQuestion;
use App\Models\User;
use App\ProjectSources\LocalDirectorySource;
use App\RepositoryScanning\Exceptions\RepositoryScanException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RepositoryScanTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $temporaryPaths = [];

    private string $workspace;

    private string $repository;

    private string $snapshotStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->temporaryDirectory('workspace');
        $this->snapshotStorage = $this->temporaryDirectory('snapshots');
        $this->repository = $this->workspace.DIRECTORY_SEPARATOR.'repository';
        File::copyDirectory(
            base_path('tests/Fixtures/Repositories/basic'),
            $this->repository,
        );

        config([
            'codeatlas.local_source_enabled' => true,
            'codeatlas.local_source_root' => $this->workspace,
            'codeatlas.repository_scan.max_file_size' => 1_048_576,
            'codeatlas.repository_scan.max_files' => 20_000,
            'codeatlas.repository_scan.max_entries' => 100_000,
            'codeatlas.repository_scan.max_total_size' => 104_857_600,
            'filesystems.disks.repository_snapshots.root' => $this->snapshotStorage,
        ]);
    }

    public function test_repository_is_materialized_as_a_private_revision_and_inventoried(): void
    {
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $revision = ProjectRevision::query()->sole();
        $run = $project->indexRuns()->with('steps')->sole();
        $paths = $revision->codeFiles()->orderBy('path')->pluck('path')->all();
        $snapshotRoot = $this->snapshotRoot($revision);

        $this->assertSame([
            'README.md',
            'src/App.php',
            'src/Domain/Thing.ts',
        ], $paths);
        $this->assertSame('completed', $run->status);
        $this->assertSame('completed', $run->steps->sole()->status);
        $this->assertSame(3, $run->statistics['files_discovered']);
        $this->assertDirectoryExists($snapshotRoot);
        $this->assertFileExists($snapshotRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'App.php');
        $this->assertStringStartsWith(
            (string) realpath($this->snapshotStorage),
            (string) realpath($snapshotRoot),
        );
        $this->assertNotSame(realpath($this->repository), realpath($snapshotRoot));

        $this->actingAs($user)
            ->get(route('projects.show', $project))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('project.source.scan.status', 'completed')
                ->where('project.source.scan.revision', $revision->identifier)
                ->where('project.source.scan.files_count', 3)
                ->where('project.source.scan.issues_count', 0)
                ->where('overview.revision.id', $revision->id)
                ->where('overview.statistics.files', 3)
                ->where('overview.profile.primary_language', 'PHP')
                ->where('sourceEndpoints.scan', route('projects.scan', $project)),
            );
    }

    public function test_scan_request_queues_the_work_instead_of_scanning_in_the_http_request(): void
    {
        Bus::fake();
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        Bus::assertDispatched(
            ScanProjectRepositoryJob::class,
            fn (ScanProjectRepositoryJob $job): bool => $job->projectId === $project->id,
        );
        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('index_runs', 0);
    }

    /** @return array<string, array{string}> */
    public static function excludedPathProvider(): array
    {
        return [
            '.env' => ['.env'],
            '.env.*' => ['.env.production'],
            '.git' => ['.git/config'],
            'vendor' => ['vendor/autoload.php'],
            'node_modules' => ['node_modules/package/index.js'],
            'storage' => ['storage/logs/application.log'],
            'bootstrap cache' => ['bootstrap/cache/packages.php'],
            'PEM private key' => ['secrets/server.pem'],
            'private key' => ['secrets/server.key'],
        ];
    }

    #[DataProvider('excludedPathProvider')]
    public function test_sensitive_and_dependency_paths_are_excluded(string $relativePath): void
    {
        $this->putRepositoryFile($relativePath, 'must not be copied');
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $revision = ProjectRevision::query()->sole();
        $this->assertDatabaseMissing('code_files', [
            'project_revision_id' => $revision->id,
            'path' => $relativePath,
        ]);
        $this->assertFileDoesNotExist(
            $this->snapshotRoot($revision).DIRECTORY_SEPARATOR.str_replace(
                '/',
                DIRECTORY_SEPARATOR,
                $relativePath,
            ),
        );
    }

    public function test_binary_files_are_skipped_and_recorded_as_an_issue(): void
    {
        $this->putRepositoryFile('assets/logo.bin', "image\0binary");
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $revision = ProjectRevision::query()->sole();
        $this->assertDatabaseMissing('code_files', [
            'project_revision_id' => $revision->id,
            'path' => 'assets/logo.bin',
        ]);
        $this->assertDatabaseHas('analysis_issues', [
            'project_id' => $project->id,
            'project_revision_id' => $revision->id,
            'code' => 'repository.binary_file',
            'source_path' => 'assets/logo.bin',
        ]);
    }

    public function test_oversized_files_are_skipped_using_project_settings(): void
    {
        $this->putRepositoryFile('src/Large.php', str_repeat('x', 32));
        [$user, $project] = $this->connectedProject();
        $project->settings()->create(['max_file_size' => 16]);

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $revision = ProjectRevision::query()->sole();
        $this->assertDatabaseMissing('code_files', [
            'project_revision_id' => $revision->id,
            'path' => 'src/Large.php',
        ]);
        $this->assertDatabaseHas('analysis_issues', [
            'project_id' => $project->id,
            'project_revision_id' => $revision->id,
            'code' => 'repository.file_too_large',
            'source_path' => 'src/Large.php',
        ]);
    }

    public function test_repository_code_is_read_but_never_executed(): void
    {
        $marker = $this->workspace.DIRECTORY_SEPARATOR.'executed.txt';
        $code = '<?php file_put_contents('.var_export($marker, true).", 'executed');";
        $this->putRepositoryFile('danger.php', $code);
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertFileDoesNotExist($marker);
        $this->assertDatabaseHas('code_files', [
            'project_id' => $project->id,
            'path' => 'danger.php',
            'content_hash' => hash('sha256', $code),
        ]);
    }

    public function test_path_traversal_in_a_stored_source_is_rejected(): void
    {
        $user = User::factory()->create();
        $project = $this->createProject($user, 'traversal');
        $this->storeLocalSource($project, '../outside');

        $this->scan($user, $project)->assertSessionHasErrors('scan');

        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('index_runs', 0);
    }

    public function test_files_outside_the_repository_root_are_never_discovered(): void
    {
        File::put($this->workspace.DIRECTORY_SEPARATOR.'outside.php', '<?php secret();');
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('code_files', [
            'project_id' => $project->id,
            'path' => 'outside.php',
        ]);
        $this->assertSame(3, $project->indexRuns()->sole()->statistics['files_discovered']);
    }

    public function test_symlink_escape_is_skipped_and_recorded(): void
    {
        $outside = $this->temporaryDirectory('outside');
        $outsideFile = $outside.DIRECTORY_SEPARATOR.'secret.php';
        File::put($outsideFile, '<?php secret();');
        $link = $this->repository.DIRECTORY_SEPARATOR.'escaped.php';

        if (! @symlink($outsideFile, $link)) {
            $this->markTestSkipped('File symlinks are not available in this environment.');
        }

        [$user, $project] = $this->connectedProject();
        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('code_files', [
            'project_id' => $project->id,
            'path' => 'escaped.php',
        ]);
        $this->assertDatabaseHas('analysis_issues', [
            'project_id' => $project->id,
            'code' => 'repository.symlink_escape',
            'source_path' => 'escaped.php',
        ]);
    }

    public function test_unreadable_or_invalid_file_is_handled_without_failing_the_scan(): void
    {
        $path = $this->repository.DIRECTORY_SEPARATOR.'unreadable.php';
        File::put($path, '<?php return true;');
        @chmod($path, 0000);

        if (is_readable($path)) {
            @chmod($path, 0600);
            File::delete($path);
            $path = $this->repository.DIRECTORY_SEPARATOR.'broken.php';

            if (! @symlink($this->repository.DIRECTORY_SEPARATOR.'missing.php', $path)) {
                $this->markTestSkipped('Unreadable files and file symlinks cannot be created here.');
            }

            $expectedCode = 'repository.symlink_skipped';
        } else {
            $expectedCode = 'repository.unreadable_file';
        }

        try {
            [$user, $project] = $this->connectedProject();
            $this->scan($user, $project)->assertSessionHasNoErrors();
            $this->assertDatabaseHas('analysis_issues', [
                'project_id' => $project->id,
                'code' => $expectedCode,
            ]);
        } finally {
            @chmod($path, 0600);
        }
    }

    public function test_code_files_use_stable_relative_paths_and_deterministic_hashes(): void
    {
        [$user, $project] = $this->connectedProject();
        $expectedContents = File::get(
            $this->repository.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'App.php',
        );

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $file = ProjectRevision::query()->sole()
            ->codeFiles()
            ->where('path', 'src/App.php')
            ->sole();
        $this->assertSame('src/App.php', $file->path);
        $this->assertSame(hash('sha256', $expectedContents), $file->content_hash);
        $this->assertSame('PHP', $file->language);
        $this->assertStringNotContainsString($this->workspace, $file->path);
    }

    public function test_repeated_scan_of_unchanged_repository_reuses_the_revision(): void
    {
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();
        $firstRevision = ProjectRevision::query()->sole();
        $firstSnapshotState = $this->directoryState($this->snapshotRoot($firstRevision));
        app(BuildRevisionChunks::class)->ensurePrepared($firstRevision->id);
        $chunks = CodeChunk::query()->orderBy('id')->get()->toArray();
        $preparation = $firstRevision->fresh()->metadata['chunk_preparation'];

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('project_revisions', 1);
        $this->assertDatabaseCount('index_runs', 2);
        $this->assertDatabaseCount('code_files', 3);
        $this->assertSame($preparation, $firstRevision->fresh()->metadata['chunk_preparation']);
        $this->assertSame($chunks, CodeChunk::query()->orderBy('id')->get()->toArray());
        $this->assertTrue(app(BuildRevisionChunks::class)->ensurePrepared($firstRevision->id)['reused']);
        $this->assertSame(
            $firstSnapshotState,
            $this->directoryState($this->snapshotRoot($firstRevision->fresh())),
        );
        $this->assertFalse(
            (bool) $project->indexRuns()->latest('id')->firstOrFail()->statistics['revision_created'],
        );
    }

    public function test_connected_laravel_orders_workflow_and_unchanged_rescan_preserve_facts_chunks_and_saved_answer(): void
    {
        File::copyDirectory(base_path('tests/Fixtures/Repositories/laravel-orders'), $this->workspace.'/orders');
        $user = User::factory()->create();
        $project = $this->createProject($user, 'laravel-orders-workflow');
        app(LocalDirectorySource::class)->connect($project, 'orders');
        config(['inertia.ssr.enabled' => false]);
        Http::preventStrayRequests();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $revision = $project->revisions()->sole();
        $facts = $this->laravelFacts($revision);
        $this->assertCount(1, $facts['routes']);
        $this->assertSame('/orders', '/'.ltrim($facts['routes'][0]['uri'], '/'));
        $this->assertSame('GET', $facts['routes'][0]['method']);
        $this->assertSame('orders.index', $facts['routes'][0]['name']);
        $this->assertSame('App\\Http\\Controllers\\OrderController@index', $facts['routes'][0]['action']);
        $this->assertSame(['auth'], json_decode($facts['routes'][0]['middleware'], true));
        $this->assertSame([6, 8], [$facts['routes'][0]['start_line'], $facts['routes'][0]['end_line']]);
        $this->assertCount(2, $facts['models']);
        $this->assertSame(['orders', 'users'], array_column($facts['models'], 'table_name'));
        $this->assertSame(['belongsTo', 'hasMany'], array_column($facts['relations'], 'relation_type'));
        $this->assertSame(['user_id', 'user_id'], array_column($facts['relations'], 'foreign_key'));
        $this->assertSame([[14, 17], [16, 19]], array_map(fn (array $row): array => [$row['start_line'], $row['end_line']], $facts['relations']));
        $this->assertSame(['orders', 'users'], array_column($facts['tables'], 'name'));
        $this->assertCount(11, $facts['columns']);
        $this->assertSame([
            'orders' => ['id', 'user_id', 'status', 'created_at', 'updated_at'],
            'users' => ['id', 'name', 'email', 'password', 'created_at', 'updated_at'],
        ], collect($facts['columns'])->groupBy('table_name')->map(fn ($columns) => $columns->pluck('name')->all())->all());
        $status = collect($facts['columns'])->first(fn (array $row): bool => $row['table_name'] === 'orders' && $row['name'] === 'status');
        $this->assertSame('pending', $status['default_value']);
        $this->assertSame(14, json_decode($status['metadata'], true)['start_line']);
        $this->assertCount(1, $facts['foreign_keys']);
        $this->assertSame(['orders', 'user_id', 'users', 'id'], array_values(array_intersect_key($facts['foreign_keys'][0], array_flip([
            'table_name', 'column_name', 'referenced_table_name', 'referenced_column_name',
        ]))));
        $this->assertSame(16, json_decode($facts['foreign_keys'][0]['metadata'], true)['start_line']);
        // The generic PHP analyzer does not index anonymous migration classes.
        $issues = DB::table('analysis_issues')->where('project_id', $project->id)->where('project_revision_id', $revision->id)->get();
        $this->assertCount(2, $issues);
        $this->assertCount(2, $issues->where('code', 'php.unsupported_anonymous_class'));
        $this->assertCount(0, $issues->where('category', 'laravel_migration'));
        $this->actingAs($user)->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
            ->has('routes', 1)->has('models', 2)->has('database.tables', 2)->has('database.columns', 11)->has('database.foreign_keys', 1)
            ->where('overview.statistics.files', 6)->where('overview.statistics.routes', 1)->where('overview.statistics.models', 2));

        $queue = Queue::getFacadeRoot();
        $this->delete(route('projects.sources.local.destroy', $project))->assertSessionHasNoErrors();
        Queue::fake();
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/api/show')
            ? Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']])
            : Http::response(['model' => 'qwen2.5-coder:1.5b', 'done' => true, 'done_reason' => 'stop', 'response' => 'GET /orders uses OrderController::index behind auth.']));
        $text = 'Which route lists orders, which controller method handles it, and which middleware protects it?';
        $response = $this->postJson(route('projects.ask.store', $project), [
            'revision_id' => $revision->id, 'question' => $text, 'model' => 'qwen2.5-coder:1.5b', 'idempotency_key' => (string) Str::uuid(),
        ])->assertAccepted();
        $question = RepositoryQuestion::query()->where('public_id', $response->json('id'))->sole();
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
        Queue::swap($queue);
        $savedQuestion = $question->fresh();
        $answer = $savedQuestion->getAttributes();
        $this->assertSame('completed', $answer['status']);
        $this->assertSame('keyword', $answer['retrieval_method']);
        $this->assertNotEmpty($savedQuestion->source_context);
        $this->assertNotEmpty($savedQuestion->source_chunks);
        $routeEvidence = collect($savedQuestion->source_chunks)->firstWhere('path', 'routes/web.php');
        $this->assertNotNull($routeEvidence);
        $this->assertLessThanOrEqual(6, $routeEvidence['start_line']);
        $this->assertGreaterThanOrEqual(8, $routeEvidence['end_line']);
        $this->assertSame($revision->id, $routeEvidence['revision_id']);
        $this->assertSame($revision->identifier, $routeEvidence['revision_identifier']);
        $this->assertContains('routes/web.php:'.$routeEvidence['start_line'].'-'.$routeEvidence['end_line'],
            array_column($savedQuestion->source_context, 'source'));
        $chunks = CodeChunk::query()->where('project_revision_id', $revision->id)->orderBy('id')->get()->toArray();
        $symbols = DB::table('code_symbols')->where('project_revision_id', $revision->id)->orderBy('id')->get()->all();
        $preparation = $revision->fresh()->metadata['chunk_preparation'];
        $context = app(BuildContext::class)->build($revision->id, $text, 'keyword', 'qwen2.5-coder:1.5b');

        $directory = app(LocalDirectorySource::class);
        $directory->connect($project, 'repository');
        $snapshot = $this->directoryState($this->snapshotRoot($revision));
        $dataset = DB::table('research_datasets')->insertGetId([
            'project_id' => $project->id, 'project_revision_id' => $revision->id,
            'dataset_id' => 'orders', 'dataset_version' => '1', 'split' => 'test', 'questions' => '[]',
        ]);
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
            ->where('project.source.display_path', 'repository')->where('overview.revision.source_directory', 'orders'));
        $this->delete(route('projects.sources.local.destroy', $project))->assertSessionHasNoErrors();
        $this->delete(route('projects.sources.local.destroy', $project))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('research_datasets', ['id' => $dataset, 'project_revision_id' => $revision->id]);
        $this->assertSame($snapshot, $this->directoryState($this->snapshotRoot($revision)));
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
            ->where('project.status', 'not_connected')->where('project.source', null)
            ->where('overview.revision.id', $revision->id)->has('database.columns', 11));
        $this->get(route('projects.index'))->assertInertia(fn (Assert $page) => $page->where('projects.0.status', 'not_connected'));
        Queue::fake();
        $this->scan($user, $project)->assertSessionHasErrors('scan');
        $this->getJson(route('projects.ask.show', [$project, $question->public_id]))->assertOk()
            ->assertJsonPath('selected_chunks', $savedQuestion->source_chunks);
        Queue::assertNothingPushed();
        Queue::swap($queue);
        $this->assertSame($answer, $question->fresh()->getAttributes());
        $this->assertSame($revision->project_source_id, app(LocalDirectorySource::class)->connect($project, 'orders')->id);

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertSame($revision->id, $project->revisions()->sole()->id);
        $run = $project->indexRuns()->latest('id')->firstOrFail();
        $this->assertSame('completed', $run->status);
        $this->assertFalse($run->statistics['revision_created']);
        $this->assertSame($facts, $this->laravelFacts($revision));
        $this->assertEquals($symbols, DB::table('code_symbols')->where('project_revision_id', $revision->id)->orderBy('id')->get()->all());
        $this->assertSame($chunks, CodeChunk::query()->where('project_revision_id', $revision->id)->orderBy('id')->get()->toArray());
        $this->assertSame($preparation, $revision->fresh()->metadata['chunk_preparation']);
        $this->assertTrue(app(BuildRevisionChunks::class)->ensurePrepared($revision->id)['reused']);
        $this->assertSame($context, app(BuildContext::class)->build($revision->id, $text, 'keyword', 'qwen2.5-coder:1.5b'));
        $this->getJson(route('projects.ask.show', [$project, $question->public_id]))->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame($answer, $question->fresh()->getAttributes());
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/api/generate')));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function laravelFacts(ProjectRevision $revision): array
    {
        $scope = fn (string $table): Builder => DB::table($table)->where($table.'.project_id', $revision->project_id)->where($table.'.project_revision_id', $revision->id);
        $queries = [
            'routes' => $scope('laravel_routes')->orderBy('uri')->orderBy('method')
                ->select(['method', 'uri', 'name', 'action', 'middleware', 'start_line', 'end_line']),
            'models' => $scope('laravel_models')->orderBy('table_name')->select(['table_name', 'connection', 'traits', 'metadata']),
            'relations' => $scope('laravel_model_relations')->join('laravel_models', 'laravel_models.id', '=', 'laravel_model_relations.laravel_model_id')
                ->selectRaw("laravel_models.metadata->>'class' as owner")
                ->addSelect(['laravel_model_relations.name', 'relation_type', 'related_model', 'foreign_key', 'local_key', 'start_line', 'end_line'])
                ->orderBy('owner')->orderBy('laravel_model_relations.name'),
            'tables' => $scope('database_tables')->orderBy('name')->select(['name', 'schema_name', 'type', 'metadata']),
            'columns' => $scope('database_columns')->join('database_tables', 'database_tables.id', '=', 'database_columns.database_table_id')
                ->orderBy('database_tables.name')->orderBy('ordinal_position')->select(['database_tables.name as table_name', 'database_columns.name', 'data_type', 'native_type', 'is_nullable', 'default_value', 'database_columns.metadata']),
            'foreign_keys' => $scope('database_foreign_keys')->join('database_tables', 'database_tables.id', '=', 'database_foreign_keys.database_table_id')
                ->join('database_foreign_key_columns', 'database_foreign_key_columns.database_foreign_key_id', '=', 'database_foreign_keys.id')
                ->join('database_columns', 'database_columns.id', '=', 'database_foreign_key_columns.database_column_id')
                ->select(['database_tables.name as table_name', 'database_columns.name as column_name', 'referenced_table_name', 'referenced_column_name', 'database_foreign_keys.metadata'])
                ->orderBy('database_tables.name')->orderBy('database_foreign_keys.name')->orderBy('database_foreign_key_columns.ordinal_position'),
            'indexes' => $scope('database_indexes')->join('database_tables', 'database_tables.id', '=', 'database_indexes.database_table_id')
                ->join('database_index_columns', 'database_index_columns.database_index_id', '=', 'database_indexes.id')
                ->select(['database_tables.name as table_name', 'database_indexes.name', 'is_unique', 'is_primary', 'expression', 'database_indexes.metadata'])
                ->orderBy('database_tables.name')->orderBy('database_indexes.name')->orderBy('ordinal_position'),
        ];

        return array_map(fn (Builder $query): array => $query->get()->map(fn (object $row): array => (array) $row)->all(), $queries);
    }

    public function test_queued_scan_rechecks_the_connection_before_creating_a_revision(): void
    {
        [$user, $project] = $this->connectedProject();
        Queue::fake();
        $this->scan($user, $project)->assertSessionHasNoErrors();
        $job = Queue::pushed(ScanProjectRepositoryJob::class)->sole();
        app(LocalDirectorySource::class)->disconnect($project);

        try {
            $job->handle(app(ScanProjectRepository::class));
            $this->fail('A queued scan started with a disconnected source.');
        } catch (RepositoryScanException $exception) {
            $this->assertSame(RepositoryScanException::sourceUnavailable()->getMessage(), $exception->getMessage());
        }

        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('index_runs', 0);
    }

    public function test_scanning_never_modifies_the_original_repository(): void
    {
        $before = $this->directoryState($this->repository);
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertSame($before, $this->directoryState($this->repository));
    }

    public function test_changed_safe_content_creates_a_new_revision(): void
    {
        [$user, $project] = $this->connectedProject();
        $this->scan($user, $project)->assertSessionHasNoErrors();
        $firstIdentifier = ProjectRevision::query()->sole()->identifier;

        $this->putRepositoryFile('src/App.php', '<?php return "changed";');
        $this->scan($user, $project)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('project_revisions', 2);
        $this->assertNotSame(
            $firstIdentifier,
            ProjectRevision::query()->latest('id')->firstOrFail()->identifier,
        );
    }

    public function test_repository_file_count_limit_fails_safely(): void
    {
        config(['codeatlas.repository_scan.max_files' => 2]);
        [$user, $project] = $this->connectedProject();

        $this->scan($user, $project)->assertSessionHasErrors('scan');

        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('index_runs', 0);
        $this->assertDirectoryDoesNotExist(
            $this->snapshotStorage.DIRECTORY_SEPARATOR.'projects',
        );
    }

    public function test_scans_and_code_files_are_isolated_by_project_owner(): void
    {
        [$firstOwner, $firstProject] = $this->connectedProject('first-project');
        $secondOwner = User::factory()->create();
        $secondProject = $this->createProject($secondOwner, 'second-project');
        File::copyDirectory(
            base_path('tests/Fixtures/Repositories/basic'),
            $this->workspace.DIRECTORY_SEPARATOR.'repository-two',
        );
        app(LocalDirectorySource::class)->connect($secondProject, 'repository-two');

        $this->scan($firstOwner, $secondProject)->assertForbidden();
        $this->scan($firstOwner, $firstProject)->assertSessionHasNoErrors();
        $this->scan($secondOwner, $secondProject)->assertSessionHasNoErrors();

        $secondRevision = $secondProject->revisions()->sole();
        $this->assertSame(3, $firstProject->revisions()->sole()->codeFiles()->count());
        $this->assertSame(3, $secondRevision->codeFiles()->count());
        $this->assertDatabaseMissing('code_files', [
            'project_id' => $firstProject->id,
            'project_revision_id' => $secondRevision->id,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->temporaryPaths) as $path) {
            File::deleteDirectory($path);
        }

        parent::tearDown();
    }

    /** @return array{User, Project} */
    private function connectedProject(string $slug = 'repository-scan'): array
    {
        $user = User::factory()->create();
        $project = $this->createProject($user, $slug);
        app(LocalDirectorySource::class)->connect($project, 'repository');

        return [$user, $project];
    }

    private function createProject(User $owner, string $slug): Project
    {
        return $owner->projects()->create([
            'name' => str($slug)->headline()->toString(),
            'slug' => $slug,
            'description' => null,
        ]);
    }

    private function scan(User $user, Project $project): TestResponse
    {
        return $this->actingAs($user)
            ->from(route('projects.show', $project))
            ->post(route('projects.scan', $project));
    }

    private function storeLocalSource(Project $project, string $path): ProjectSource
    {
        $source = $project->sources()->create([
            'type' => ProjectSourceType::LocalDirectory->value,
            'name' => 'Local directory',
        ]);
        $local = new LocalProjectSource(['path' => $path]);
        $local->project()->associate($project);
        $source->local()->save($local);

        return $source;
    }

    private function putRepositoryFile(string $path, string $contents): void
    {
        $absolutePath = $this->repository.DIRECTORY_SEPARATOR.str_replace(
            '/',
            DIRECTORY_SEPARATOR,
            $path,
        );
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, $contents);
    }

    private function snapshotRoot(ProjectRevision $revision): string
    {
        $metadata = $revision->metadata;
        $this->assertIsArray($metadata);
        $this->assertIsArray($metadata['snapshot'] ?? null);
        $path = $metadata['snapshot']['path'] ?? null;
        $this->assertIsString($path);

        return $this->snapshotStorage.DIRECTORY_SEPARATOR.str_replace(
            '/',
            DIRECTORY_SEPARATOR,
            $path,
        );
    }

    private function temporaryDirectory(string $label): string
    {
        $path = sys_get_temp_dir()
            .DIRECTORY_SEPARATOR
            .'codeatlas-'.$label.'-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($path);
        $this->temporaryPaths[] = $path;

        return $path;
    }

    /** @return array<string, string> */
    private function directoryState(string $root): array
    {
        $state = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root,
                RecursiveDirectoryIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $relativePath = str_replace(
                '\\',
                '/',
                substr($entry->getPathname(), strlen(rtrim($root, '/\\')) + 1),
            );

            if ($entry->isLink()) {
                $target = readlink($entry->getPathname());
                $state[$relativePath] = 'link:'.($target === false ? '' : $target);
            } elseif ($entry->isDir()) {
                $state[$relativePath] = 'directory';
            } else {
                $hash = hash_file('sha256', $entry->getPathname());
                $state[$relativePath] = 'file:'.($hash === false ? '' : $hash);
            }
        }

        ksort($state, SORT_STRING);

        return $state;
    }
}
