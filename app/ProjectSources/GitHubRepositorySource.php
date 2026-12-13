<?php

namespace App\ProjectSources;

use App\Actions\Projects\GenerateProjectProfile;
use App\Actions\Projects\ScanProjectRepository;
use App\Enums\ProjectSourceType;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\IndexRun;
use App\Models\Project;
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

    /**
     * @param  array<string,mixed>  $selection
     * @param  list<array{path:string,hash:string,size:int}>  $manifest
     */
    public function publish(Project $project, array $selection, string $tree, array $manifest, int $excluded, Closure $verify): void
    {
        DB::transaction(function () use ($project, $selection, $tree, $manifest, $excluded, $verify) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '3s'");
            }
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::authorize('update', $locked);
            if ($locked->connectedSources()->exists()) {
                throw new RuntimeException('Source conflict.', 409);
            }
            $verify();
            $source = $locked->sources()->firstOrCreate([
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
            $source->update(['metadata' => $provenance + [
                'active' => true, 'revision_id' => $revision->id, 'run_id' => $run->id,
                'accepted' => count($manifest), 'excluded' => $excluded,
            ]]);
            // The project has a single profile, even when we reactivate an older revision.
            if ($run->status === 'completed' && ! $locked->profile()->where('metadata->project_revision_id', $revision->id)->exists()) {
                $this->profile->handle($revision);
            }
            $verify();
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
