<?php

namespace App\Console\Commands;

use App\Models\AiEvaluationRun;
use App\Models\ResearchExperiment;
use App\Research\AiEvaluationReport;
use App\Research\AiEvaluationWorkflow;
use App\Research\AiJudge;
use App\Research\ResearchFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ResearchAiEvaluateCommand extends Command
{
    protected $signature = 'research:ai-evaluate {experiment}
        {--action=status : status, start, pause, resume, sample, or export}
        {--run= : AI evaluation run ID, required for pause/resume/sample/export}
        {--scope=primary : primary or diagnostic}
        {--allow-external : Explicitly consent to sending source and experiment content to the configured external judge}
        {--size=24 : Validation sample size}
        {--seed=42 : Validation sample seed}';

    protected $description = 'Inspect or explicitly start a separate blind AI grading campaign; status never calls a judge';

    public function handle(AiEvaluationWorkflow $workflow, AiEvaluationReport $report, AiJudge $judge, ResearchFiles $files): int
    {
        try {
            $experiment = ResearchExperiment::query()->findOrFail($this->argument('experiment'));
            $action = $this->option('action');
            if ($action === 'status') {
                $plan = $workflow->plan($experiment, (string) $this->option('scope'));
                try {
                    $config = $judge->configuration();
                    $configuration = array_intersect_key($config, array_flip(['provider', 'model', 'url', 'external', 'prompt_version', 'rubric_version']));
                } catch (InvalidArgumentException $error) {
                    $configuration = ['error' => $error->getMessage()];
                }
                $result = ['experiment' => $experiment->id, 'eligible' => count($plan['attempts']), 'case_counts' => $plan['counts'],
                    'configuration' => $configuration, 'migration_required' => ! Schema::hasTable('ai_evaluation_runs'),
                    'runs' => Schema::hasTable('ai_evaluation_runs') ? AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)
                        ->get(['id', 'status', 'scope'])->toArray() : [], 'judge_called' => false];
            } elseif ($action === 'start') {
                $run = $workflow->start($experiment, (int) $experiment->owner_id, (bool) $this->option('allow-external'), (string) $this->option('scope'));
                $result = $report->runSummary($run);
            } else {
                if (! in_array($action, ['pause', 'resume', 'sample', 'export'], true) || ! ctype_digit((string) $this->option('run'))) {
                    throw new InvalidArgumentException('Choose a valid action and an explicit --run ID.');
                }
                $run = AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)->findOrFail($this->option('run'));
                if ($action === 'pause') {
                    $workflow->pause($run);
                } elseif ($action === 'resume') {
                    $workflow->resume($run);
                } elseif ($action === 'sample') {
                    $size = filter_var($this->option('size'), FILTER_VALIDATE_INT);
                    $seed = filter_var($this->option('seed'), FILTER_VALIDATE_INT);
                    if ($size === false || $seed === false) {
                        throw new InvalidArgumentException('Sample size and seed must be integers.');
                    }
                    $report->sample($run, $size, $seed);
                }
                $result = $action === 'export' ? $files->writeBundle($experiment->experiment_identity, 'ai-evaluation', [
                    'ai-evaluation.json' => json_encode(['format_version' => 'ai-evaluation-v1', ...$report->data($run, export: true)], ResearchFiles::JSON_FLAGS | JSON_PRETTY_PRINT),
                ]) : $report->runSummary($run->fresh());
            }
            $this->line(json_encode($result, ResearchFiles::JSON_FLAGS | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
