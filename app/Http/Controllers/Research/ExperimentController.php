<?php

namespace App\Http\Controllers\Research;

use App\Actions\Research\ManageResearchDataset;
use App\Http\Controllers\Controller;
use App\Http\Requests\Research\StoreResearchExperimentRequest;
use App\Jobs\PrepareResearchExperimentJob;
use App\Jobs\RunResearchExperimentBatchJob;
use App\Models\Project;
use App\Models\ResearchDataset;
use App\Models\ResearchExperiment;
use App\Models\ThesisExperimentAttempt;
use App\Models\User;
use App\Research\CreateResearchExperiment;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExperimentController extends Controller
{
    public function index(Project $project, ManageResearchDataset $datasets): Response
    {
        $this->authorizeProject($project);
        $experiments = ResearchExperiment::query()->where('project_id', $project->id)->latest('id')->get()
            ->map(fn (ResearchExperiment $experiment): array => $this->summary($experiment));

        return Inertia::render('projects/research/experiments/index', [
            'project' => $project->only(['id', 'name']), 'experiments' => $experiments,
            'datasets' => ResearchDataset::query()->where('project_id', $project->id)->where('status', 'frozen')
                ->orderBy('id')->get()->map(fn (ResearchDataset $dataset): array => [
                    'id' => $dataset->id, 'dataset_id' => $dataset->dataset_id, 'version' => $dataset->dataset_version,
                    'sha256' => $dataset->frozen_sha256, 'revision' => $dataset->revision->identifier,
                    'fingerprint' => $datasets->fingerprint($dataset->revision),
                    'questions' => count($dataset->questionRows()),
                ]),
            'configuration' => ['protocol' => config('thesis.protocol_version'), 'models' => config('thesis.models'),
                'methods' => config('thesis.methods')],
            'endpoints' => ['store' => route('projects.research.experiments.store', $project),
                'show' => route('projects.research.experiments.show', [$project, '__EXPERIMENT__'])],
        ]);
    }

    public function store(StoreResearchExperimentRequest $request, Project $project, CreateResearchExperiment $create): RedirectResponse
    {
        $this->authorizeProject($project);
        $dataset = ResearchDataset::query()->findOrFail($request->integer('dataset_id'));
        abort_unless((int) $dataset->project_id === (int) $project->id, 404);
        $owner = $request->user();
        assert($owner instanceof User);
        $experiment = $create->handle($project, $dataset, $owner, $request->integer('repetitions'));
        PrepareResearchExperimentJob::dispatch($experiment->id);

        return to_route('projects.research.experiments.show', [$project, $experiment]);
    }

    public function show(Project $project, ResearchExperiment $experiment): Response
    {
        $this->authorizeExperiment($project, $experiment);
        $resultsUnlocked = $experiment->getAttribute('results_unlocked_at') !== null;
        $heartbeat = $experiment->getAttribute('heartbeat_at');
        $staleBefore = now()->subSeconds(RunResearchExperimentBatchJob::TIMEOUT_SECONDS + 120);
        if ($experiment->status === 'running' && $heartbeat instanceof CarbonInterface && $heartbeat->lt($staleBefore)) {
            ResearchExperiment::query()->whereKey($experiment->id)->where('status', 'running')
                ->where('heartbeat_at', '<', $staleBefore)
                ->update(['status' => 'interrupted', 'safe_error' => __('ui.research.experiment_interrupted'), 'finished_at' => now()]);
            $experiment->refresh();
        }

        return Inertia::render('projects/research/experiments/show', [
            'project' => $project->only(['id', 'name']), 'experiment' => $this->summary($experiment),
            'failure_summary' => $this->failureSummary($experiment),
            'failures' => ! $resultsUnlocked || $experiment->experiment_identity === null ? [] : ThesisExperimentAttempt::query()
                ->where('project_id', $project->id)->where('experiment_key', $experiment->experiment_identity)
                ->whereIn('status', ['failed', 'incomplete'])->latest('id')->limit(50)
                ->get(['id', 'question_id', 'requested_model', 'method', 'repetition_index', 'status'])
                ->map(fn (ThesisExperimentAttempt $attempt): array => $attempt->only(['id', 'question_id', 'requested_model', 'method', 'repetition_index', 'status'])),
            'configuration' => $resultsUnlocked ? ['protocol' => config('thesis.protocol_version'),
                'models' => config('thesis.models'), 'methods' => config('thesis.methods')] : null,
            'endpoints' => ['index' => route('projects.research.experiments.index', $project),
                'start' => route('projects.research.experiments.start', [$project, $experiment]),
                'resume' => route('projects.research.experiments.resume', [$project, $experiment]),
                'evaluation' => route('projects.research.experiments.evaluation', [$project, $experiment]),
                'results' => route('projects.research.experiments.results', [$project, $experiment])],
        ]);
    }

    public function start(Project $project, ResearchExperiment $experiment): RedirectResponse
    {
        $this->authorizeExperiment($project, $experiment);
        $identity = DB::transaction(function () use ($experiment): string {
            $locked = ResearchExperiment::query()->lockForUpdate()->findOrFail($experiment->id);
            if ($locked->status !== 'ready' || ! $locked->experiment_identity) {
                throw ValidationException::withMessages(['experiment' => __('ui.research.experiment_not_ready')]);
            }
            $identity = (string) Str::uuid();
            $locked->forceFill(['status' => 'queued', 'execution_identity' => $identity, 'batch_number' => 1,
                'started_at' => now(), 'heartbeat_at' => now(), 'finished_at' => null])->save();

            return $identity;
        });
        RunResearchExperimentBatchJob::dispatch($experiment->id, $identity, 1)->onConnection('redis')->onQueue('research');

        return back();
    }

    public function resume(Request $request, Project $project, ResearchExperiment $experiment): RedirectResponse
    {
        $this->authorizeExperiment($project, $experiment);
        $request->validate(['recover' => ['sometimes', 'boolean']]);
        $recover = $request->boolean('recover');
        [$identity, $retryBeforeAttemptId] = DB::transaction(function () use ($experiment, $project, $recover): array {
            $locked = ResearchExperiment::query()->lockForUpdate()->findOrFail($experiment->id);
            if (! $locked->canResume()) {
                throw ValidationException::withMessages(['experiment' => __('ui.research.experiment_not_resumable')]);
            }
            $retryFailures = $locked->failed_cases > 0 || $locked->incomplete_cases > 0;
            if ($recover && ! $retryFailures) {
                throw ValidationException::withMessages(['experiment' => __('ui.research.experiment_not_resumable')]);
            }
            $retryBeforeAttemptId = $retryFailures ? (int) ThesisExperimentAttempt::query()->where('project_id', $project->id)
                ->where('experiment_key', $locked->experiment_identity)->max('id') : null;
            $identity = (string) Str::uuid();
            $locked->forceFill(['status' => 'queued', 'execution_identity' => $identity, 'batch_number' => 1,
                'manual_retry_rounds' => $locked->manual_retry_rounds + ($retryFailures ? 1 : 0), 'heartbeat_at' => now(), 'finished_at' => null,
                'safe_error' => null])->save();

            return [$identity, $retryBeforeAttemptId];
        });
        RunResearchExperimentBatchJob::dispatch($experiment->id, $identity, 1,
            retryFailed: $retryBeforeAttemptId !== null, retryBeforeAttemptId: $retryBeforeAttemptId,
            recover: $recover)->onConnection('redis')->onQueue('research');

        return back();
    }

    private function authorizeProject(Project $project): void
    {
        Gate::authorize('view', $project);
    }

    /** @return array{output_limit: int, connection_or_timeout: int, other: int} */
    private function failureSummary(ResearchExperiment $experiment): array
    {
        $counts = ['output_limit' => 0, 'connection_or_timeout' => 0, 'other' => 0];
        if ($experiment->experiment_identity === null) {
            return $counts;
        }
        $history = ThesisExperimentAttempt::query()->where('project_id', $experiment->project_id)
            ->where('experiment_key', $experiment->experiment_identity)->latest('id')->get(['id', 'case_key', 'status']);
        $ids = $history->groupBy('case_key')->filter(fn ($attempts): bool => ! $attempts->contains('status', 'successful'))
            ->map(fn ($attempts): int => $attempts->first()->id);
        foreach (ThesisExperimentAttempt::query()->whereIn('id', $ids)->cursor() as $attempt) {
            $inference = $attempt->details()['inference'] ?? [];
            $reason = ($inference['completion']['stop_reason'] ?? null) === 'length' ? 'output_limit'
                : (in_array($inference['error']['message'] ?? null, [
                    'Ollama generation failed: connection failure or timeout.',
                    'Ollama model inspection failed: connection failure or timeout.',
                ], true) ? 'connection_or_timeout' : 'other');
            $counts[$reason]++;
        }

        return $counts;
    }

    private function authorizeExperiment(Project $project, ResearchExperiment $experiment): void
    {
        $this->authorizeProject($project);
        abort_unless((int) $experiment->project_id === (int) $project->id, 404);
    }

    /** @return array<string, mixed> */
    private function summary(ResearchExperiment $experiment): array
    {
        return [...$experiment->only(['id', 'status', 'repetitions', 'total_cases', 'preparation_total', 'preparation_completed',
            'attempted_cases', 'completed_cases', 'failed_cases', 'incomplete_cases', 'pending_cases', 'skipped_cases', 'safe_error',
            'started_at', 'heartbeat_at', 'finished_at', 'dataset_sha256', 'revision_fingerprints']),
            'can_resume' => $experiment->canResume(),
            'dataset' => ['id' => $experiment->dataset->id, 'name' => $experiment->dataset->dataset_id,
                'version' => $experiment->dataset->dataset_version, 'revision' => $experiment->dataset->revision->identifier]];
    }
}
