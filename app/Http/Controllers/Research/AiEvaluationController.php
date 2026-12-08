<?php

namespace App\Http\Controllers\Research;

use App\Http\Controllers\Controller;
use App\Http\Requests\Research\ReviewAiEvaluationRequest;
use App\Http\Requests\Research\StartAiEvaluationRequest;
use App\Http\Requests\Research\StoreAssistedAiEvaluationRequest;
use App\Models\AiEvaluation;
use App\Models\AiEvaluationRun;
use App\Models\Project;
use App\Models\ResearchExperiment;
use App\Research\AiEvaluationInput;
use App\Research\AiEvaluationReport;
use App\Research\AiEvaluationWorkflow;
use App\Research\AiJudge;
use App\Research\ManualEvaluation;
use App\Research\ResearchFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AiEvaluationController extends Controller
{
    public function index(Request $request, Project $project, ResearchExperiment $experiment, AiJudge $judge, AiEvaluationReport $report, AiEvaluationInput $input, AiEvaluationWorkflow $workflow): Response
    {
        $this->authorizeExperiment($project, $experiment);
        if ($request->query('mode') !== 'automatic') {
            return $this->assisted($request, $project, $experiment, $report, $input, $workflow);
        }
        try {
            $config = $judge->configuration();
            $configuration = array_intersect_key($config, array_flip(['provider', 'model', 'url', 'external', 'timeout',
                'max_output_tokens', 'concurrency', 'requests_per_minute', 'max_attempts', 'prompt_version', 'rubric_version']));
            $configuration['related_family'] = stripos($config['model'], 'qwen') !== false;
            $configuration['confirmation_hash'] = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
            $error = null;
        } catch (InvalidArgumentException $exception) {
            $configuration = null;
            $error = $exception->getMessage();
        }
        $migrated = Schema::hasTable('ai_evaluation_runs');
        if (! $migrated) {
            $configuration = null;
            $error = 'Apply the AI evaluation database migration before starting.';
        }
        $runs = $migrated ? AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)->latest('id')->get()
            ->filter(fn ($run): bool => ($run->configuration['origin'] ?? null) !== 'AI-assisted')->values() : collect();
        $selected = $request->has('run') ? $runs->firstWhere('id', $request->integer('run')) : $runs->first();
        abort_if($request->has('run') && $selected === null, 404);
        $filter = in_array($request->query('filter'), ['all', 'sample', 'review'], true) ? $request->string('filter')->toString() : 'all';
        $base = route('projects.research.experiments.ai.index', [$project, $experiment]);

        return Inertia::render('projects/research/experiments/ai-evaluate', [
            'project' => $project->only(['id', 'name']), 'experiment' => $experiment->only(['id', 'status']),
            'configuration' => $configuration, 'configuration_error' => $error,
            'runs' => $runs->map(fn ($run): array => ['id' => $run->id, 'scope' => $run->scope, 'status' => $run->status,
                'model' => $run->configuration['model']]),
            'evaluation' => $selected === null ? null : $report->data($selected, $request->integer('page', 1), $filter),
            'endpoints' => ['index' => $base, 'start' => $base,
                'human' => route('projects.research.experiments.evaluation', [$project, $experiment]),
                'pause' => $selected === null ? null : $base.'/'.$selected->id.'/pause',
                'resume' => $selected === null ? null : $base.'/'.$selected->id.'/resume',
                'sample' => $selected === null ? null : $base.'/'.$selected->id.'/sample',
                'export' => $selected === null ? null : $base.'/'.$selected->id.'/export',
                'review' => $selected === null ? null : $base.'/'.$selected->id.'/reviews/__ITEM__'],
        ]);
    }

    public function start(StartAiEvaluationRequest $request, Project $project, ResearchExperiment $experiment, AiEvaluationWorkflow $workflow): RedirectResponse
    {
        $this->authorizeExperiment($project, $experiment);
        try {
            $run = $request->input('mode') === 'assisted'
                ? $workflow->startAssisted($experiment, (int) $request->user()->id, $request->string('evaluator')->toString())
                : $workflow->start($experiment, (int) $request->user()->id, $request->boolean('external_opt_in'),
                    $request->string('scope')->toString(), $request->string('configuration_hash')->toString());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['ai_evaluation' => $exception->getMessage()]);
        }

        return to_route('projects.research.experiments.ai.index', [$project, $experiment, 'run' => $run->id,
            'mode' => $request->input('mode') === 'assisted' ? 'assisted' : 'automatic', 'filter' => 'pilot']);
    }

    public function pause(Project $project, ResearchExperiment $experiment, AiEvaluationRun $run, AiEvaluationWorkflow $workflow): RedirectResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        $workflow->pause($run);

        return back();
    }

    public function resume(Project $project, ResearchExperiment $experiment, AiEvaluationRun $run, AiEvaluationWorkflow $workflow): RedirectResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        try {
            $workflow->resume($run);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['ai_evaluation' => $exception->getMessage()]);
        }

        return back();
    }

    public function sample(Request $request, Project $project, ResearchExperiment $experiment, AiEvaluationRun $run, AiEvaluationReport $report): RedirectResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        $data = $request->validate(['size' => ['required', 'integer', 'between:1,1000'], 'seed' => ['required', 'integer', 'min:0']]);
        try {
            $report->sample($run, (int) $data['size'], (int) $data['seed']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['ai_evaluation' => $exception->getMessage()]);
        }

        return to_route('projects.research.experiments.ai.index', [$project, $experiment, 'mode' => 'automatic', 'run' => $run->id, 'filter' => 'sample']);
    }

    public function review(ReviewAiEvaluationRequest $request, Project $project, ResearchExperiment $experiment,
        AiEvaluationRun $run, AiEvaluation $item, AiEvaluationWorkflow $workflow): RedirectResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        abort_unless($item->ai_evaluation_run_id === $run->id, 404);
        $data = $request->validated();
        try {
            $workflow->review($run, $item, (int) $request->user()->id, $data['decision'],
                isset($data['score']) ? (int) $data['score'] : null, $data['fact_coverage'] ?? [], $data['notes'] ?? '');
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['ai_evaluation' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('ui.research.ai_human_saved')]);

        return back();
    }

    public function export(Request $request, Project $project, ResearchExperiment $experiment, AiEvaluationRun $run, AiEvaluationReport $report, AiEvaluationInput $input): StreamedResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        if (($run->configuration['origin'] ?? null) === 'AI-assisted') {
            $filter = $request->query('filter') === 'pilot' ? 'pilot' : 'completed';
            $data = $report->assistedAnalysisExport($run, $input, $filter);
            if ($request->query('format') === 'csv') {
                return response()->streamDownload(function () use ($data, $report): void {
                    echo $report->assistedAnalysisCsv($data);
                }, 'ai-assisted-'.$run->id.'-'.$filter.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
            }

            return response()->streamDownload(function () use ($data): void {
                echo json_encode(['format_version' => 'ai-assisted-analysis-v1', ...$data], ResearchFiles::JSON_FLAGS | JSON_PRETTY_PRINT);
            }, 'ai-assisted-'.$run->id.'-'.$filter.'.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
        }
        $data = $report->data($run, export: true);

        return response()->streamDownload(function () use ($data): void {
            echo json_encode(['format_version' => 'ai-evaluation-v1', ...$data], ResearchFiles::JSON_FLAGS | JSON_PRETTY_PRINT);
        }, 'ai-evaluation-'.$run->id.'.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    public function storeAssisted(StoreAssistedAiEvaluationRequest $request, Project $project, ResearchExperiment $experiment,
        AiEvaluationRun $run, AiEvaluation $item, AiEvaluationWorkflow $workflow): RedirectResponse
    {
        $this->authorizeRun($project, $experiment, $run);
        abort_unless($item->ai_evaluation_run_id === $run->id, 404);
        $data = $request->validated();
        $data['score'] = (int) $data['score'];
        $data['fact_coverage'] = array_map(fn ($v): bool => (bool) $v, $data['fact_coverage']);
        $data['needs_human_review'] = $request->boolean('needs_human_review');
        $data['review_reason'] = $data['review_reason'] ?? '';
        try {
            $saved = $workflow->saveAssisted($run, $item, (int) $request->user()->id, $data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['ai_evaluation' => $exception->getMessage()]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $saved ? 'AI-assisted evaluation saved.' : 'Identical AI-assisted evaluation already saved.']);

        return back();
    }

    private function assisted(Request $request, Project $project, ResearchExperiment $experiment, AiEvaluationReport $report, AiEvaluationInput $input, AiEvaluationWorkflow $workflow): Response
    {
        $migrated = Schema::hasTable('ai_evaluations');
        $runs = $migrated ? AiEvaluationRun::query()->where('research_experiment_id', $experiment->id)->latest('id')->get()
            ->filter(fn ($run): bool => ($run->configuration['origin'] ?? null) === 'AI-assisted')->values() : collect();
        $selected = $request->has('run') ? $runs->firstWhere('id', $request->integer('run')) : $runs->first();
        abort_if($request->has('run') && $selected === null, 404);
        $filter = in_array($request->query('filter'), ['all', 'pending', 'pilot', 'completed', 'review', 'reviewed', 'sample'], true) ? (string) $request->query('filter') : 'pending';
        $base = route('projects.research.experiments.ai.index', [$project, $experiment]);
        $error = $migrated ? null : 'Apply the AI evaluation database migration before starting.';
        $evaluation = null;
        $preview = null;
        try {
            if ($selected !== null) {
                $evaluation = $report->assistedData($selected, $input, $request->integer('page', 1), $filter);
            } elseif ($migrated) {
                $preview = $report->assistedPreview($experiment, $workflow, $input, $request->integer('page', 1));
            }
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }

        return Inertia::render('projects/research/experiments/ai-evaluate', [
            'project' => $project->only(['id', 'name']), 'experiment' => $experiment->only(['id', 'status']),
            'assisted' => ['error' => $error, 'evaluation' => $evaluation, 'preview' => $preview,
                'runs' => $runs->map(fn ($run): array => ['id' => $run->id, 'evaluator' => $run->configuration['evaluator']]),
                'rubric' => ['version' => ManualEvaluation::RUBRIC, 'scores' => ManualEvaluation::SCORES,
                    'source' => 'app/Research/ManualEvaluation.php; docs/evaluation-and-exports.md',
                    'fact_rule' => 'The reviewer independently judges every supplied required fact using a boolean in the original order. `true` means correctly supported by the answer; `false` means missing, incorrect or unsupported. Coverage is `count(true) / count(required_facts)`. Correctness is a separate human judgment, never computed from coverage or matching words. Optional notes identify missing facts/unsupported claims.',
                    'missing_rules' => 'No separate rules for contradictions or refusals to answer are defined in rubric 1.0.0 or the frozen dataset.'],
                'base' => $base, 'human' => route('projects.research.experiments.evaluation', [$project, $experiment])],
        ]);
    }

    private function authorizeExperiment(Project $project, ResearchExperiment $experiment): void
    {
        Gate::authorize('view', $project);
        abort_unless($experiment->project_id === $project->id, 404);
    }

    private function authorizeRun(Project $project, ResearchExperiment $experiment, AiEvaluationRun $run): void
    {
        $this->authorizeExperiment($project, $experiment);
        abort_unless($run->research_experiment_id === $experiment->id, 404);
    }
}
