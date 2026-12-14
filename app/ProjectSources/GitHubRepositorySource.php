<?php

namespace App\ProjectSources;

use App\Actions\Projects\GenerateProjectProfile;
use App\Actions\Projects\ScanProjectRepository;
use App\Enums\ProjectSourceType;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\IndexRun;
use App\Models\Project;
use App\Models\ProjectSource;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

final class GitHubRepositorySource
{
    public function __construct(private RepositorySnapshotMaterializer $materializer, private ScanProjectRepository $scanner, private GenerateProjectProfile $profile) {}

    public static function binding(ProjectSource $source): string
    {
        $info = $source->getAttribute('metadata');

        return hash('sha256', json_encode([$source->id, $source->external_id, $info['app_id'], $info['installation_id'], $info['branch'], $info['generation'] ?? $info['imported_at']], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $repo */
    public function checked(Project $project, string $binding, string $sha, array $repo, Closure $verify): void
    {
        DB::transaction(function () use ($project, $binding, $sha, $repo, $verify) {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::authorize('update', $locked);
            $source = $this->current($locked, $binding, $sha);
            $info = $source->getAttribute('metadata');
            $source->update(['metadata' => array_intersect_key($repo, array_flip(['name', 'owner', 'full_name', 'visibility'])) + ['checked_at' => now()->toIso8601String()] + $info]);
            $verify();
        });
    }

    public function current(Project $project, string $binding, string $sha): ProjectSource
    {
        $source = $project->githubSource();
        if (! $source || self::binding($source) !== $binding || $source->getAttribute('metadata')['sha'] !== $sha) {
            throw new RuntimeException('Source changed.', 409);
        }

        return $source;
    }

    /**
     * @param  array<string,mixed>  $selection
     * @param  list<array{path:string,hash:string,size:int}>  $manifest
     */
    public function publish(Project $project, array $selection, string $tree, array $manifest, int $excluded, Closure $verify, ?string $binding = null): bool
    {
        return DB::transaction(function () use ($binding, $project, $selection, $tree, $manifest, $excluded, $verify) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '3s'");
            }
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::authorize('update', $locked);
            if ($binding === null && $locked->connectedSources()->exists()) {
                throw new RuntimeException('Source conflict.', 409);
            }
            $verify();
            $source = $binding !== null ? $this->current($locked, $binding, $selection['previous_sha']) : $locked->sources()->firstOrCreate([
                'type' => ProjectSourceType::GitHubRepository->value,
                'external_id' => (string) $selection['repository_id'],
            ], ['name' => 'GitHub #'.$selection['repository_id']]);
            $snapshot = $this->materializer->materialize($locked, $source, $tree, $manifest);
            $revision = $snapshot->revision;
            $metadata = $revision->getAttribute('metadata');
            $provenance = [
                'app_id' => config('services.github.id'), 'installation_id' => $selection['installation_id'],
                'repository_id' => $selection['repository_id'], 'owner' => $selection['owner'], 'name' => $selection['name'],
                'full_name' => $selection['full_name'], 'visibility' => $selection['visibility'],
                'branch' => $selection['branch'], 'sha' => $selection['sha'], 'imported_at' => now()->toIso8601String(),
            ];
            // A content revision may correspond to multiple Git commits or refs.
            $key = hash('sha256', $selection['sha']."\0".$selection['branch']);
            $metadata['redact_index_errors'] = true;
            $metadata['github_imports'][$key] ??= $provenance;
            $revision->update(['metadata' => $metadata] + ($snapshot->revisionCreated ? [
                'branch' => mb_strlen($selection['branch']) <= 255 ? $selection['branch'] : null, 'commit_hash' => $selection['sha'],
            ] : []));
            $run = $revision->indexRuns()->latest('id')->first();
            if (! $run || $run->status === 'failed') {
                $run = $this->scanner->createIndexRun($locked, $snapshot);
                DB::afterCommit(fn () => $this->enqueue($run));
            }
            $previous = $source->getAttribute('metadata');
            $source->update(['metadata' => $provenance + [
                'generation' => $binding === null ? bin2hex(random_bytes(16)) : ($previous['generation'] ?? $previous['imported_at']),
                'checked_at' => $binding === null ? null : now()->toIso8601String(),
                'active' => true, 'revision_id' => $revision->id, 'run_id' => $run->id,
                'accepted' => count($manifest), 'excluded' => $excluded,
            ]]);
            // The project has a single profile, even when we reactivate an older revision.
            if ($run->status === 'completed' && ! $locked->profile()->where('metadata->project_revision_id', $revision->id)->exists()) {
                $this->profile->handle($revision);
            }
            $verify();

            return $snapshot->revisionCreated;
        });
    }

    private function enqueue(IndexRun $run): void
    {
        try {
            Queue::pushOn('indexing', new IndexProjectRevisionStageJob($run->project_revision_id, $run->id, 'scan', claimScan: true));
        } catch (Throwable) {
            $run->update(['status' => 'failed', 'completed_at' => now(), 'failure_reason' => 'Could not enqueue indexing.']);
        }
    }

    public function disconnect(Project $project, int $runId): void
    {
        DB::transaction(function () use ($project, $runId) {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::authorize('update', $locked);
            $source = $locked->githubSource();
            $metadata = $source?->getAttribute('metadata');
            abort_unless($source && $metadata['run_id'] === $runId, 409);
            $metadata['active'] = false;
            $metadata['disconnected_at'] = now()->toIso8601String();
            $source->update(['metadata' => $metadata]);
        });
    }
}
