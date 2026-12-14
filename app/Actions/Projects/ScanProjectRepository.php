<?php

namespace App\Actions\Projects;

use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\AnalysisIssue;
use App\Models\IndexRun;
use App\Models\IndexRunStep;
use App\Models\Project;
use App\Models\ProjectSource;
use App\PhpAnalysis\PhpRevisionAnalyzer;
use App\ProjectSources\LocalDirectorySource;
use App\ProjectSources\PrepareLocalDirectoryRevision;
use App\RepositoryScanning\Exceptions\RepositoryScanException;
use App\RepositoryScanning\RepositoryInventoryScanner;
use App\RepositoryScanning\RepositoryPreparationIssue;
use App\RepositoryScanning\ResolvedRepositorySnapshot;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ScanProjectRepository
{
    public function __construct(
        private readonly LocalDirectorySource $localDirectory,
        private readonly PrepareLocalDirectoryRevision $prepareLocalDirectory,
        private readonly RepositoryInventoryScanner $scanner,
        private readonly PhpRevisionAnalyzer $phpAnalyzer,
        private readonly GenerateProjectProfile $generateProjectProfile,
    ) {}

    public function assertSourceAvailable(Project $project): void
    {
        $this->sourceFor($project);
    }

    public function handle(Project $project): IndexRun
    {
        $source = $this->sourceFor($project);

        $snapshot = $this->prepareLocalDirectory->prepare($project, $source);
        $run = DB::transaction(function () use ($project, $source, $snapshot) {
            $this->assertLocalScanCanStart($project, $source);
            $run = new IndexRun(['status' => 'pending', 'trigger' => 'manual']);
            $run->project()->associate($project);
            $snapshot->revision->indexRuns()->save($run);

            return $run;
        });

        $step = new IndexRunStep([
            'name' => 'repository_inventory',
            'status' => 'pending',
        ]);
        $step->project()->associate($project);
        $step->revision()->associate($snapshot->revision);
        $run->steps()->save($step);

        $startedAt = now();
        $run->update([
            'status' => 'running',
            'started_at' => $startedAt,
        ]);
        $step->update([
            'status' => 'running',
            'started_at' => $startedAt,
        ]);

        try {
            foreach ($snapshot->issues as $issue) {
                $this->persistIssue($project, $run, $issue);
            }

            $statistics = $this->scanner->scan($snapshot);
            $phpAnalysis = $this->phpAnalyzer->analyze(
                $snapshot->revision,
                $snapshot->rootPath,
                $run,
            );
            $this->generateProjectProfile->handle($snapshot->revision);
            $completedAt = now();
            $step->update([
                'status' => 'completed',
                'completed_at' => $completedAt,
                'records_processed' => $statistics['file_count'],
                'metadata' => [
                    'size_bytes' => $statistics['size_bytes'],
                    'php_files_analyzed' => $phpAnalysis->filesAnalyzed,
                    'php_symbols' => $phpAnalysis->symbolsPersisted,
                    'php_relations' => $phpAnalysis->relationsPersisted,
                    'laravel_routes' => $phpAnalysis->routesPersisted,
                    'laravel_models' => $phpAnalysis->modelsPersisted,
                    'laravel_model_relations' => $phpAnalysis->modelRelationsPersisted,
                    'database_tables' => $phpAnalysis->databaseTablesPersisted,
                    'database_columns' => $phpAnalysis->databaseColumnsPersisted,
                    'database_indexes' => $phpAnalysis->databaseIndexesPersisted,
                    'database_foreign_keys' => $phpAnalysis->databaseForeignKeysPersisted,
                ],
            ]);
            $run->update([
                'status' => 'completed',
                'completed_at' => $completedAt,
                'statistics' => [
                    'files_discovered' => $statistics['file_count'],
                    'size_bytes' => $statistics['size_bytes'],
                    'issues_count' => count($snapshot->issues) + $phpAnalysis->issuesPersisted,
                    'php_files_analyzed' => $phpAnalysis->filesAnalyzed,
                    'php_symbols' => $phpAnalysis->symbolsPersisted,
                    'php_relations' => $phpAnalysis->relationsPersisted,
                    'laravel_routes' => $phpAnalysis->routesPersisted,
                    'snapshot_fingerprint' => $snapshot->fingerprint,
                    'laravel_models' => $phpAnalysis->modelsPersisted,
                    'laravel_model_relations' => $phpAnalysis->modelRelationsPersisted,
                    'database_tables' => $phpAnalysis->databaseTablesPersisted,
                    'database_columns' => $phpAnalysis->databaseColumnsPersisted,
                    'database_indexes' => $phpAnalysis->databaseIndexesPersisted,
                    'database_foreign_keys' => $phpAnalysis->databaseForeignKeysPersisted,
                    'revision_created' => $snapshot->revisionCreated,
                ],
            ]);

            return $run->refresh()->load('revision');
        } catch (Throwable $exception) {
            $failedAt = now();
            $reason = $exception instanceof RepositoryScanException
                ? $exception->getMessage()
                : 'The repository scan failed unexpectedly.';
            $step->update([
                'status' => 'failed',
                'completed_at' => $failedAt,
                'failure_reason' => $reason,
            ]);
            $run->update([
                'status' => 'failed',
                'completed_at' => $failedAt,
                'failure_reason' => $reason,
            ]);

            if ($exception instanceof RepositoryScanException) {
                throw $exception;
            }

            throw new RepositoryScanException(
                'The repository scan failed unexpectedly.',
                previous: $exception,
            );
        }
    }

    /** Prepare a revision and hand the actual indexing stages to the queue. */
    public function start(Project $project): IndexRun
    {
        $source = $this->sourceFor($project);
        $snapshot = $this->prepareLocalDirectory->prepare($project, $source);
        $run = DB::transaction(function () use ($project, $source, $snapshot) {
            $this->assertLocalScanCanStart($project, $source);
            $run = $this->createIndexRun($project, $snapshot);
            IndexProjectRevisionStageJob::dispatch($snapshot->revision->id, $run->id, 'scan')->onQueue('indexing')->afterCommit();

            return $run;
        });

        return $run;
    }

    private function assertLocalScanCanStart(Project $project, ProjectSource $source): void
    {
        Project::query()->lockForUpdate()->findOrFail($project->id);
        $active = $this->sourceFor($project);
        if (! $active->is($source) || $active->local?->path !== $source->local?->path
            || $project->indexRuns()->where('trigger', 'retry')->whereIn('status', ['pending', 'running'])->exists()) {
            throw RepositoryScanException::sourceUnavailable();
        }
    }

    public function createIndexRun(Project $project, ResolvedRepositorySnapshot $snapshot, string $trigger = 'manual'): IndexRun
    {
        $run = new IndexRun(['status' => 'pending', 'trigger' => $trigger]);
        $run->project()->associate($project);
        $snapshot->revision->indexRuns()->save($run);

        foreach (['scan', 'php_analysis', 'laravel_analysis', 'database_analysis', 'relation_resolution', 'persistence', 'project_profile', 'finalize'] as $name) {
            $step = new IndexRunStep(['name' => $name, 'status' => 'pending']);
            $step->project()->associate($project);
            $step->revision()->associate($snapshot->revision);
            $run->steps()->save($step);
        }

        foreach ($snapshot->issues as $issue) {
            $this->persistIssue($project, $run, $issue);
        }

        $run->update([
            'status' => 'running',
            'started_at' => now(),
            'statistics' => [
                'issues_count' => count($snapshot->issues),
                'snapshot_fingerprint' => $snapshot->fingerprint,
                'revision_created' => $snapshot->revisionCreated,
            ],
        ]);

        return $run->refresh()->load('revision');
    }

    private function persistIssue(
        Project $project,
        IndexRun $run,
        RepositoryPreparationIssue $issue,
    ): void {
        $model = new AnalysisIssue([
            'severity' => $issue->severity,
            'category' => 'repository_preparation',
            'code' => $issue->code,
            'title' => $issue->title,
            'description' => $issue->description,
            'source_path' => $issue->path,
        ]);
        $model->project()->associate($project);
        $model->revision()->associate($run->revision);
        $model->run()->associate($run);
        $model->save();
    }

    private function sourceFor(Project $project): ProjectSource
    {
        $source = $this->localDirectory->findFor($project);

        if ($source === null || ! $this->localDirectory->isAvailable($source)) {
            throw RepositoryScanException::sourceUnavailable();
        }

        return $source;
    }
}
