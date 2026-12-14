<?php

namespace App\Actions\Projects;

use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\IndexRun;
use App\Models\Project;
use App\RepositoryScanning\Exceptions\RepositoryScanException;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class RetryProjectIndexing
{
    public function __construct(
        private readonly RepositorySnapshotMaterializer $snapshots,
        private readonly ScanProjectRepository $indexing,
    ) {}

    public function handle(Project $project, int $revisionId, int $runId): string
    {
        // GitHub imports and synchronization use this same project lock.
        $lock = Cache::lock("github:import:{$project->id}", 90);
        if (! $lock->get()) {
            return 'busy';
        }

        try {
            $run = $project->activeIndexRun();
            if (($state = $this->eligibility($project, $run, $revisionId, $runId)) !== null) {
                return $state;
            }

            try {
                $snapshot = $this->snapshots->verify($project->revisions()->findOrFail($revisionId));
            } catch (RepositoryScanException) {
                return 'unavailable';
            }

            $dispatched = true;
            $state = DB::transaction(function () use ($project, $snapshot, $revisionId, $runId, &$dispatched) {
                $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
                Gate::authorize('update', $locked);
                if (($state = $this->eligibility($locked, $locked->activeIndexRun(), $revisionId, $runId)) !== null) {
                    return $state;
                }

                $next = $this->indexing->createIndexRun($locked, $snapshot, 'retry');

                $source = $snapshot->revision->source;
                $upload = $source->activeUpload()->first();
                if ($upload !== null) {
                    $upload->update(['index_run_id' => $next->id, 'enqueued' => true]);
                } elseif ($source->is($locked->githubSource())) {
                    $metadata = $source->getAttribute('metadata');
                    $metadata['run_id'] = $next->id;
                    $source->update(['metadata' => $metadata]);
                }

                DB::afterCommit(function () use ($next, &$dispatched) {
                    try {
                        Queue::pushOn('indexing', new IndexProjectRevisionStageJob($next->project_revision_id, $next->id, 'scan', claimScan: true));
                    } catch (Throwable) {
                        $dispatched = false;
                        $next->failPendingStage('scan', __('ui.projects.scan.retry_dispatch_failed'));
                    }
                });

                return 'accepted';
            });

            return $dispatched ? $state : 'dispatch_failed';
        } finally {
            $lock->release();
        }
    }

    private function eligibility(Project $project, ?IndexRun $run, int $revisionId, int $runId): ?string
    {
        if ($run === null || $run->project_revision_id !== $revisionId) {
            return 'inactive';
        }
        if ($project->indexRuns()->whereIn('status', ['pending', 'running'])->exists()) {
            return 'running';
        }
        if ($run->status !== 'failed' || $run->id !== $runId) {
            return 'ineligible';
        }

        return null;
    }
}
