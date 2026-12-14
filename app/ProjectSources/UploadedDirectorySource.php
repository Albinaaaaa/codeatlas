<?php

namespace App\ProjectSources;

use App\Actions\Projects\ScanProjectRepository;
use App\Enums\ProjectSourceType;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\Project;
use App\Models\ProjectSource;
use App\Models\RepositoryUpload;
use App\RepositoryScanning\Exceptions\RepositoryScanException;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use App\RepositoryScanning\ResolvedRepositorySnapshot;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class UploadedDirectorySource
{
    public function __construct(
        private readonly UploadManifest $validator,
        private readonly RepositoryUploadStaging $staging,
        private readonly RepositorySnapshotMaterializer $materializer,
        private readonly ScanProjectRepository $scanner,
        private readonly Filesystem $files,
    ) {}

    public function publish(Project $project, int $id): RepositoryUpload
    {
        return DB::transaction(function () use ($project, $id) {
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $upload = RepositoryUpload::query()->where('project_id', $project->id)->lockForUpdate()->findOrFail($id);
            if ($upload->state !== 'published') {
                abort_if($project->indexRuns()->where('trigger', 'retry')->whereIn('status', ['pending', 'running'])->exists(), 409, 'Indexing recovery is in progress.');
                abort_if($upload->expires_at->isPast(), 410);
                abort_unless($upload->state === 'ready', 409, 'Complete the upload before publishing.');
                abort_if($project->connectedSources()->where('type', '!=', ProjectSourceType::UploadedDirectory->value)->exists(), 409, 'Disconnect the active source first.');
                $source = $project->sources()->firstOrCreate(['type' => ProjectSourceType::UploadedDirectory->value, 'name' => 'Uploaded directory']);
                $snapshot = $this->snapshot($project, $source, $upload);
                if ($snapshot->revisionCreated) {
                    $metadata = $snapshot->revision->getAttribute('metadata');
                    $metadata['upload'] = ['id' => $upload->id, 'folder' => $upload->folder];
                    $snapshot->revision->update(['metadata' => $metadata]);
                }
                $run = $this->scanner->createIndexRun($project, $snapshot);
                $this->deactivate($project);
                $upload->update([
                    'state' => 'published', 'active' => true, 'project_source_id' => $source->id,
                    'project_revision_id' => $snapshot->revision->id, 'index_run_id' => $run->id,
                ]);
            }
            DB::afterCommit(function () use ($upload) {
                $this->staging->removeFiles($upload);
                $this->enqueue($upload->id);
            });

            return $upload;
        });
    }

    private function snapshot(Project $project, ProjectSource $source, RepositoryUpload $upload): ResolvedRepositorySnapshot
    {
        $manifest = $this->validator->validate($upload->manifest);
        $this->staging->complete($upload);
        $directory = Storage::disk('repository_uploads')->path((string) $upload->id);
        $tree = $directory.'/tree-'.bin2hex(random_bytes(16));
        $this->files->makeDirectory($tree, 0700);
        try {
            $expected = [];
            foreach ($manifest as $slot => $entry) {
                $target = $tree.'/'.$entry['path'];
                $this->files->ensureDirectoryExists(dirname($target), 0700);
                abort_unless($this->files->copy($directory.'/'.$slot, $target), 503, 'Could not prepare uploaded files.');
                $expected[] = ['path' => $entry['path'], 'hash' => $entry['sha256'], 'size' => $entry['size']];
            }
            usort($expected, fn ($a, $b) => strcmp($a['path'], $b['path']));

            return $this->materializer->materialize($project, $source, $tree, $expected);
        } catch (RepositoryScanException $exception) {
            report($exception);
            abort(422, 'The complete upload could not be verified within repository snapshot limits.');
        } finally {
            $this->files->deleteDirectory($tree);
        }
    }

    private function enqueue(int $id): void
    {
        DB::transaction(function () use ($id) {
            $receipt = RepositoryUpload::query()->lockForUpdate()->findOrFail($id);
            if ($receipt->enqueued) {
                return;
            }
            try {
                $job = new IndexProjectRevisionStageJob($receipt->project_revision_id, $receipt->index_run_id, 'scan', $receipt->id);
                Queue::pushOn('indexing', $job->beforeCommit());
            } catch (Throwable $exception) {
                report($exception);
                abort(503, 'Publication saved. Retry publish to enqueue indexing.');
            }
            $receipt->update(['enqueued' => true]);
        });
    }

    public function disconnect(Project $project): void
    {
        DB::transaction(function () use ($project) {
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $this->deactivate($project);
        });
    }

    private function deactivate(Project $project): void
    {
        RepositoryUpload::query()->where('project_id', $project->id)->where('active', true)->update(['active' => false]);
    }
}
