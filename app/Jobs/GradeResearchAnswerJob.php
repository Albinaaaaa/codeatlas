<?php

namespace App\Jobs;

use App\Research\AiEvaluationWorkflow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

class GradeResearchAnswerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TIMEOUT = 780;

    public int $timeout = self::TIMEOUT;

    // Lock/rate-limit releases do not consume the persisted per-case judge retry allowance.
    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public string $claimToken;

    public function __construct(public readonly int $evaluationId, public readonly string $executionIdentity)
    {
        $this->claimToken = (string) Str::uuid();
        $this->onConnection('redis')->onQueue('ai-evaluation');
    }

    public function handle(AiEvaluationWorkflow $workflow): void
    {
        $delay = $workflow->process($this->evaluationId, $this->executionIdentity, $this->claimToken);
        if ($delay !== null) {
            $this->release($delay);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(AiEvaluationWorkflow::class)->interrupted($this->evaluationId, $this->executionIdentity, $this->claimToken);
    }
}
