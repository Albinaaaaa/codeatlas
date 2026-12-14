<?php

namespace App\Jobs;

use App\Actions\Projects\RunProjectIndexingStage;
use App\Models\IndexRun;
use App\Models\IndexRunStep;
use App\Models\RepositoryUpload;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class IndexProjectRevisionStageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public bool $claimScan = false;

    public function __construct(
        public int $revisionId,
        public int $indexRunId,
        public string $stage,
        public ?int $uploadId = null,
        bool $claimScan = false,
    ) {
        $this->claimScan = $claimScan;
    }

    public function handle(RunProjectIndexingStage $runner): void
    {
        // A broker acknowledgement can be lost after delivery. Claim this run's
        // first step once, even if the publisher retries during that window.
        if ((isset($this->uploadId) || $this->claimScan) && ! DB::transaction(function (): bool {
            if (isset($this->uploadId)) {
                $receipt = RepositoryUpload::query()->where('project_revision_id', $this->revisionId)
                    ->where('index_run_id', $this->indexRunId)->lockForUpdate()->find($this->uploadId);
                if ($receipt === null) {
                    return false;
                }

                $receipt->update(['enqueued' => true]);
            }

            return IndexRunStep::query()->where('index_run_id', $this->indexRunId)
                ->where('name', 'scan')->where('status', 'pending')->update(['status' => 'running']) === 1;
        })) {
            return;
        }
        $runner->handle($this->revisionId, $this->indexRunId, $this->stage);
    }

    public function failed(): void
    {
        IndexRun::query()->where('project_revision_id', $this->revisionId)->find($this->indexRunId)
            ?->failPendingStage($this->stage, 'The indexing job could not finish.', pendingOnly: false);
    }

    public function uniqueId(): string
    {
        return $this->revisionId.':'.$this->indexRunId.':'.$this->stage;
    }
}
