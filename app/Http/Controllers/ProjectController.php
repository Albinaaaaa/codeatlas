<?php

namespace App\Http\Controllers;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\DescribeProjectRevision;
use App\Actions\Projects\GitHubAuthorization;
use App\Http\Requests\StoreProjectRequest;
use App\Models\IndexRun;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\RepositoryUpload;
use App\Models\User;
use App\ProjectSources\LocalDirectorySource;
use App\ProjectSources\UploadManifest;
use App\RepositoryScanning\RepositoryFilePolicy;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Project::class);

        $user = $request->user();
        assert($user instanceof User);

        $projects = $user->projects()
            ->select(['id', 'user_id', 'name', 'slug', 'description', 'created_at'])
            ->withExists('connectedSources')
            ->latest()
            ->get()
            ->map(fn (Project $project): array => $this->projectData($project));

        return Inertia::render('projects/index', [
            'projects' => $projects,
            'githubInvalid' => $request->session()->get('github_invalid', false),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Project::class);

        return Inertia::render('projects/create');
    }

    public function store(
        StoreProjectRequest $request,
        CreateProject $createProject,
    ): RedirectResponse {
        $user = $request->user();
        assert($user instanceof User);

        $project = $createProject->handle($user, $request->projectData());

        return to_route('projects.show', $project);
    }

    public function show(
        Project $project,
        LocalDirectorySource $localDirectory,
        GitHubAuthorization $github,
        DescribeProjectRevision $describe,
        ?ProjectRevision $revision = null,
    ): Response {
        Gate::authorize('view', $project);

        $project->loadExists('connectedSources');
        if ($revision !== null) {
            return $this->historical($project, $revision, $describe);
        }

        $localSourceEnabled = $localDirectory->isEnabled();
        $source = $localSourceEnabled
            ? $localDirectory->findFor($project)
            : null;
        $latestRun = $source === null
            ? null
            : $project->indexRuns()
                ->whereHas(
                    'revision',
                    fn ($query) => $query->where('project_source_id', $source->id),
                )
                ->with(['revision', 'steps'])
                ->latest('id')
                ->first();

        $upload = RepositoryUpload::query()->where('project_id', $project->id)->where('active', true)->first();
        $uploaded = null;
        if ($upload !== null) {
            $latestRun = $project->indexRuns()->with(['revision', 'steps'])->findOrFail($upload->index_run_id);
            $uploaded = ['type' => 'uploaded_directory', 'id' => $upload->project_source_id, 'folder' => $upload->folder,
                'revision_id' => $upload->project_revision_id, 'run_id' => $latestRun->id, 'scan' => $this->scanData($latestRun)];
        }
        $remote = $project->githubSource();
        $connected = null;
        if ($remote !== null) {
            $info = $remote->getAttribute('metadata');
            $latestRun = $project->indexRuns()->with(['revision', 'steps'])->findOrFail($info['run_id']);
            $connected = ['type' => $remote->type, 'id' => $remote->id, 'status' => $latestRun->status, 'sync_resume' => $github->syncResume($project), 'checked_at' => $info['checked_at'] ?? null]
                + array_intersect_key($info, array_flip(['full_name', 'visibility', 'branch', 'sha', 'accepted', 'excluded', 'run_id', 'revision_id']));
        }
        $revision = $latestRun->revision ?? ($source === null ? $project->revisions()->latest('id')->first() : null);

        $retry = $latestRun?->status === 'failed'
            && ($source === null || $project->activeIndexRun()?->is($latestRun))
            && str_starts_with($latestRun->revision->identifier, 'snapshot:sha256:')
            ? ['url' => route('projects.indexing.retry', $project), 'revision_id' => $latestRun->project_revision_id, 'run_id' => $latestRun->id]
            : null;

        return Inertia::render('projects/show', [
            'indexingRetry' => $retry,
            'github' => fn () => $github->picker($project),
            'project' => [
                ...$this->projectData($project),
                'source' => $connected ?? $uploaded ?? ($source?->local === null
                    ? null
                    : [
                        'id' => $source->id,
                        'type' => $source->type,
                        'display_path' => $localDirectory->displayPath($source),
                        'status' => $localDirectory->isAvailable($source)
                            ? 'available'
                            : 'unavailable',
                        'scan' => $latestRun === null
                            ? null
                            : $this->scanData($latestRun),
                    ]),
            ],
            'uploadOptions' => fn () => [
                'base' => url("/projects/{$project->id}/uploads"),
                'disconnect' => url("/projects/{$project->id}/sources/uploaded"),
                'localConflict' => $upload === null && (bool) $project->getAttribute('connected_sources_exists'),
                'limits' => UploadManifest::limits($project),
                'exclusions' => RepositoryFilePolicy::exclusions(),
            ],
            'sourceEndpoints' => $localSourceEnabled
                ? [
                    'directories' => route('projects.sources.local.directories', $project),
                    'local' => route('projects.sources.local.update', $project),
                    'scan' => route('projects.scan', $project),
                ]
                : null,
            'localSourceEnabled' => $localSourceEnabled,
            'localSourceConfigured' => $localDirectory->isConfigured(),
            ...$this->analysis($project, $revision, $connected),
        ]);
    }

    private function historical(Project $project, ProjectRevision $revision, DescribeProjectRevision $describe): Response
    {
        $revision->load(['source', 'latestIndexRun', 'lastSuccessfulIndexRun']);
        $analyzed = $revision->lastSuccessfulIndexRun !== null;
        $snapshot = $analyzed && $describe->hasSnapshot($revision);
        $active = $project->pinnedRevisionId() ?? $project->activeIndexRun()?->project_revision_id;
        $github = $project->githubSource()?->getAttribute('metadata') ?? [];
        $currentCommit = ($github['revision_id'] ?? null) === $revision->id;
        $commit = $describe->provenance($revision)[0] ?? null;
        $source = [
            'full_name' => $currentCommit ? $github['full_name'] : ($commit['repository'] ?? $describe->sourceName($revision)),
            'branch' => $currentCommit ? $github['branch'] : ($commit['branch'] ?? $revision->branch),
            'sha' => $currentCommit ? $github['sha'] : ($commit['sha'] ?? $revision->commit_hash),
        ];

        return Inertia::render('projects/show', [
            'project' => $this->projectData($project) + ['source' => null],
            'viewedRevision' => [
                'id' => $revision->id,
                'identifier' => $revision->identifier,
                'active' => $active === $revision->id,
                'analysis_available' => $analyzed,
                'snapshot_available' => $snapshot,
                'ask_url' => $snapshot && $revision->latestIndexRun?->status === 'completed'
                    ? route('projects.revisions.ask', [$project, $revision])
                    : null,
            ],
            ...$this->analysis($project, $analyzed ? $revision : null, $source, historical: true),
        ]);
    }

    /** @param array<string,mixed>|null $source
     * @return array<string,mixed>
     */
    private function analysis(Project $project, ?ProjectRevision $revision, ?array $source, bool $historical = false): array
    {
        return [
            'routes' => fn () => $this->routesFor($project, $revision?->id),
            'models' => fn () => $this->modelsFor($project, $revision?->id),
            'asyncStructure' => [],
            'database' => fn () => $this->databaseFor($project, $revision?->id),
            'overview' => fn () => $this->overviewFor($project, $revision, $source, $historical),
        ];
    }

    /**
     * @param  array<string,mixed>|null  $github
     * @return array<string, mixed>
     */
    private function overviewFor(Project $project, ?ProjectRevision $revision, ?array $github, bool $historical = false): array
    {
        if ($revision === null) {
            return [
                'revision' => null, 'last_analysis' => null, 'profile' => null,
                'technologies' => [], 'statistics' => [], 'async' => [], 'issues' => [],
            ];
        }

        $projectId = (int) $project->id;
        $revisionId = (int) $revision->id;
        $scope = static fn ($query) => $query->where('project_id', $projectId)->where('project_revision_id', $revisionId);
        $run = $historical ? $revision->lastSuccessfulIndexRun : $project->indexRuns()->where('project_revision_id', $revisionId)->latest('id')->first();
        $statistics = [
            'files' => DB::table('code_files')->where($scope)->count(),
            'php_symbols' => DB::table('code_symbols')->where($scope)->count(),
            'routes' => DB::table('laravel_routes')->where($scope)->count(),
            'models' => DB::table('laravel_models')->where($scope)->count(),
            'database_tables' => DB::table('database_tables')->where($scope)->count(),
            'jobs' => DB::table('code_symbol_roles')->where($scope)->where('role', 'job')->count(),
            'events' => DB::table('code_symbol_roles')->where($scope)->where('role', 'event')->count(),
            'listeners' => DB::table('code_symbol_roles')->where($scope)->where('role', 'listener')->count(),
            'issues' => DB::table('analysis_issues')->where($scope)->count(),
        ];
        $async = DB::table('code_symbol_roles as roles')
            ->join('code_symbols as symbols', 'symbols.id', '=', 'roles.code_symbol_id')
            ->where('roles.project_id', $projectId)->where('roles.project_revision_id', $revisionId)
            ->whereIn('roles.role', ['job', 'event', 'listener'])
            ->orderBy('symbols.qualified_name')->orderBy('roles.role')
            ->get(['symbols.id', 'symbols.qualified_name', 'symbols.kind', 'roles.role'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->qualified_name, 'kind' => (string) $row->kind, 'role' => (string) $row->role])
            ->all();
        $issues = DB::table('analysis_issues')->where($scope)->latest('id')->limit(20)->get()
            ->map(fn (object $issue): array => ['id' => (int) $issue->id, 'severity' => (string) $issue->severity, 'title' => (string) $issue->title, 'source_path' => $issue->source_path, 'start_line' => $issue->start_line === null ? null : (int) $issue->start_line])
            ->all();

        $startedAt = $run?->getAttribute('started_at');
        $completedAt = $run?->getAttribute('completed_at');

        $metadata = $revision->getAttribute('metadata');

        return [
            'revision' => ['id' => $revisionId, 'identifier' => (string) $revision->identifier, 'source_directory' => $github['full_name'] ?? (! $historical && is_array($metadata) ? ($metadata['source_directory'] ?? $metadata['upload']['folder'] ?? null) : null), 'branch' => $github['branch'] ?? $revision->branch, 'commit_hash' => $github['sha'] ?? $revision->commit_hash, 'message' => $historical ? null : $revision->message],
            'last_analysis' => $run === null ? null : ['status' => $run->status, 'started_at' => $startedAt instanceof CarbonInterface ? $startedAt->toISOString() : null, 'completed_at' => $completedAt instanceof CarbonInterface ? $completedAt->toISOString() : null, 'failure_reason' => $historical ? null : $run->failure_reason],
            'profile' => $project->profile()->where('metadata->project_revision_id', $revisionId)->first()?->only(['summary', 'architecture', 'primary_language', 'framework', 'framework_version']),
            'technologies' => $project->technologies()->where('metadata->project_revision_id', $revisionId)->orderBy('category')->orderBy('name')->get(['name', 'category', 'version', 'confidence'])->map(fn ($technology): array => $technology->toArray())->all(),
            'statistics' => $statistics,
            'async' => $async,
            'issues' => $issues,
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     slug: string,
     *     description: string|null,
     *     status: 'connected'|'not_connected',
     *     created_at: string
     * }
     */
    private function projectData(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'slug' => $project->slug,
            'description' => $project->description,
            'status' => $project->getAttribute('connected_sources_exists')
                ? 'connected'
                : 'not_connected',
            'created_at' => $project->created_at?->toISOString() ?? '',
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     revision: string,
     *     files_count: int,
     *     issues_count: int,
     *     completed_at: string|null,
     *     failure_reason: string|null,
     *     steps: list<array{name:string,status:string,records_processed:int,metadata:array<string,mixed>,failure_reason:string|null}>
     * }
     */
    private function scanData(IndexRun $run): array
    {
        $statisticsValue = $run->getAttribute('statistics');
        $statistics = is_array($statisticsValue) ? $statisticsValue : [];
        $completedAt = $run->getAttribute('completed_at');

        return [
            'status' => $run->status,
            'revision' => $run->revision->identifier,
            'files_count' => (int) ($statistics['files_discovered'] ?? 0),
            'issues_count' => (int) ($statistics['issues_count'] ?? 0),
            'completed_at' => $completedAt instanceof CarbonInterface
                ? $completedAt->toISOString()
                : null,
            'failure_reason' => $run->failure_reason,
            'steps' => $run->steps->map(fn ($step): array => [
                'name' => (string) $step->name,
                'status' => (string) $step->status,
                'records_processed' => (int) $step->records_processed,
                'metadata' => is_array($step->getAttribute('metadata')) ? $step->getAttribute('metadata') : [],
                'failure_reason' => $step->failure_reason,
            ])->values()->all(),
        ];
    }

    /**
     * @return list<array{
     *   id: int, code_symbol_id: int, class: string, table_name: string|null,
     *   connection: string|null, source_path: string, start_line: int|null, end_line: int|null,
     *   configuration: array<string, mixed>, relations: list<array<string, mixed>>
     * }>
     */
    private function modelsFor(Project $project, ?int $revisionId): array
    {
        if ($revisionId === null) {
            return [];
        }

        $relations = DB::table('laravel_model_relations as relations')
            ->join('code_files as files', 'files.id', '=', 'relations.code_file_id')
            ->where('relations.project_id', $project->id)
            ->where('relations.project_revision_id', $revisionId)
            ->orderBy('relations.name')
            ->select('relations.*', 'files.path as source_path')
            ->get()
            ->groupBy('laravel_model_id');

        return DB::table('laravel_models as models')
            ->join('code_symbols as symbols', 'symbols.id', '=', 'models.code_symbol_id')
            ->join('code_files as files', 'files.id', '=', 'symbols.code_file_id')
            ->where('models.project_id', $project->id)
            ->where('models.project_revision_id', $revisionId)
            ->orderBy('symbols.qualified_name')
            ->select('models.*', 'symbols.qualified_name', 'symbols.start_line', 'symbols.end_line', 'files.path as source_path')
            ->get()
            ->map(function (object $model) use ($relations): array {
                $metadata = json_decode((string) $model->metadata, true, flags: JSON_THROW_ON_ERROR);

                return [
                    'id' => (int) $model->id,
                    'code_symbol_id' => (int) $model->code_symbol_id,
                    'class' => (string) $model->qualified_name,
                    'table_name' => is_string($model->table_name) ? $model->table_name : null,
                    'connection' => is_string($model->connection) ? $model->connection : null,
                    'source_path' => (string) $model->source_path,
                    'start_line' => $model->start_line === null ? null : (int) $model->start_line,
                    'end_line' => $model->end_line === null ? null : (int) $model->end_line,
                    'configuration' => $metadata['configuration'] ?? [],
                    'relations' => ($relations->get($model->id) ?? collect())
                        ->map(function (object $relation): array {
                            $metadata = json_decode((string) $relation->metadata, true, flags: JSON_THROW_ON_ERROR);

                            return [
                                'id' => (int) $relation->id,
                                'name' => (string) $relation->name,
                                'relation_type' => (string) $relation->relation_type,
                                'related_model' => (string) $relation->related_model,
                                'related_laravel_model_id' => $relation->related_laravel_model_id === null ? null : (int) $relation->related_laravel_model_id,
                                'foreign_key' => $relation->foreign_key,
                                'local_key' => $relation->local_key,
                                'pivot_table' => $relation->pivot_table,
                                'source_path' => (string) $relation->source_path,
                                'start_line' => $relation->start_line === null ? null : (int) $relation->start_line,
                                'end_line' => $relation->end_line === null ? null : (int) $relation->end_line,
                                'arguments' => $metadata['arguments'] ?? [],
                            ];
                        })->values()->all(),
                ];
            })->all();
    }

    /**
     * @return list<array{
     *     id: int,
     *     method: string,
     *     uri: string,
     *     name: string|null,
     *     controller: string|null,
     *     middleware: list<string>,
     *     source_path: string,
     *     start_line: int|null,
     *     end_line: int|null
     * }>
     */
    private function routesFor(Project $project, ?int $revisionId): array
    {

        if ($revisionId === null) {
            return [];
        }

        return DB::table('laravel_routes')
            ->join('code_files', function ($join): void {
                $join->on('code_files.project_id', '=', 'laravel_routes.project_id')
                    ->on('code_files.project_revision_id', '=', 'laravel_routes.project_revision_id')
                    ->on('code_files.id', '=', 'laravel_routes.code_file_id');
            })
            ->where('laravel_routes.project_id', $project->id)
            ->where('laravel_routes.project_revision_id', $revisionId)
            ->orderBy('laravel_routes.uri')
            ->orderBy('laravel_routes.method')
            ->select([
                'laravel_routes.id',
                'laravel_routes.method',
                'laravel_routes.uri',
                'laravel_routes.name',
                'laravel_routes.action',
                'laravel_routes.middleware',
                'laravel_routes.start_line',
                'laravel_routes.end_line',
                'code_files.path as source_path',
            ])
            ->get()
            ->map(function (object $route): array {
                $middleware = is_string($route->middleware)
                    ? json_decode($route->middleware, true)
                    : $route->middleware;

                return [
                    'id' => (int) $route->id,
                    'method' => (string) $route->method,
                    'uri' => (string) $route->uri,
                    'name' => is_string($route->name) ? $route->name : null,
                    'controller' => $route->action === 'Closure' ? null : (string) $route->action,
                    'middleware' => is_array($middleware)
                        ? array_values(array_filter($middleware, is_string(...)))
                        : [],
                    'source_path' => (string) $route->source_path,
                    'start_line' => $route->start_line === null ? null : (int) $route->start_line,
                    'end_line' => $route->end_line === null ? null : (int) $route->end_line,
                ];
            })
            ->all();
    }

    /** @return array{tables:list<array<string,mixed>>, columns:list<array<string,mixed>>, indexes:list<array<string,mixed>>, foreign_keys:list<array<string,mixed>>} */
    private function databaseFor(Project $project, ?int $revisionId): array
    {
        if ($revisionId === null) {
            return ['tables' => [], 'columns' => [], 'indexes' => [], 'foreign_keys' => []];
        }
        $where = fn ($query) => $query->where('project_id', $project->id)->where('project_revision_id', $revisionId);

        return [
            'tables' => DB::table('database_tables')->where($where)->orderBy('name')->get()->map(fn (object $row): array => [
                'id' => (int) $row->id, 'name' => (string) $row->name, 'schema_name' => (string) $row->schema_name,
                'metadata' => json_decode((string) $row->metadata, true) ?: [],
            ])->all(),
            'columns' => DB::table('database_columns')->where($where)->orderBy('database_table_id')->orderBy('ordinal_position')->get()->map(fn (object $row): array => [
                'id' => (int) $row->id, 'database_table_id' => (int) $row->database_table_id, 'name' => (string) $row->name,
                'data_type' => (string) $row->data_type, 'native_type' => $row->native_type, 'is_nullable' => (bool) $row->is_nullable,
                'default_value' => $row->default_value, 'metadata' => json_decode((string) $row->metadata, true) ?: [],
            ])->all(),
            'indexes' => DB::table('database_indexes')->where($where)->orderBy('database_table_id')->orderBy('name')->get()->map(fn (object $row): array => [
                'id' => (int) $row->id, 'database_table_id' => (int) $row->database_table_id, 'name' => (string) $row->name,
                'is_unique' => (bool) $row->is_unique, 'is_primary' => (bool) $row->is_primary,
                'columns' => DB::table('database_index_columns')->where('database_index_id', $row->id)->orderBy('ordinal_position')->pluck('expression')->all(),
                'metadata' => json_decode((string) $row->metadata, true) ?: [],
            ])->all(),
            'foreign_keys' => DB::table('database_foreign_keys')->where($where)->orderBy('database_table_id')->orderBy('name')->get()->map(fn (object $row): array => [
                'id' => (int) $row->id, 'database_table_id' => (int) $row->database_table_id, 'name' => (string) $row->name,
                'referenced_table_name' => (string) $row->referenced_table_name,
                'columns' => DB::table('database_foreign_key_columns as key_columns')->join('database_columns as columns', 'columns.id', '=', 'key_columns.database_column_id')->where('key_columns.database_foreign_key_id', $row->id)->orderBy('key_columns.ordinal_position')->get()->map(fn (object $column): array => ['column' => (string) $column->name, 'referenced_column' => (string) $column->referenced_column_name])->all(),
                'metadata' => json_decode((string) $row->metadata, true) ?: [],
            ])->all(),
        ];
    }
}
