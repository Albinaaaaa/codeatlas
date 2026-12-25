<?php

namespace App\Http\Controllers\AskCodeAtlas;

use App\AskCodeAtlas\GroqPilot;
use App\AskCodeAtlas\ProductModelCatalog;
use App\AskCodeAtlas\RecoverStaleQuestions;
use App\Http\Controllers\Controller;
use App\Http\Requests\AskCodeAtlas\StoreQuestionRequest;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\RepositoryQuestion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RepositoryQuestionController extends Controller
{
    public function index(Project $project, RecoverStaleQuestions $recovery, ?ProjectRevision $revision = null): JsonResponse
    {
        $this->authorizeProject($project);
        $user = request()->user();
        assert($user instanceof User);
        $recovery->handle($user->id, $project->id);

        $active = $project->pinnedRevisionId() ?? $project->activeIndexRun()?->project_revision_id;
        $revisions = ProjectRevision::query()->where('project_id', $project->id)
            ->when($revision, fn ($query) => $query->whereKey($revision->id))
            ->whereHas('indexRuns', fn ($query) => $query->where('project_id', $project->id)->where('status', 'completed'))
            ->when($active, fn ($query) => $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$active]))
            ->latest('id')->get()->filter(fn (ProjectRevision $revision): bool => $revision->snapshotFingerprint() !== null)
            ->map(fn (ProjectRevision $revision): array => [
                'id' => $revision->id,
                'identifier' => $revision->identifier,
                'fingerprint' => $revision->snapshotFingerprint(),
            ])->values();

        $questions = RepositoryQuestion::query()->with('revision')->where('user_id', $user->id)->where('project_id', $project->id)
            ->when($revision, fn ($query) => $query->where('project_revision_id', $revision->id))
            ->latest('id')->limit(50)->get()->map(fn (RepositoryQuestion $question): array => [
                'id' => $question->public_id,
                'question' => $question->question,
                'model' => $question->requested_model,
                'provider' => $question->requested_provider ?? 'ollama',
                'retrieval_method' => $question->retrieval_method,
                'retrieval_version' => $question->retrievalVersion(),
                'chunking_profile' => $question->chunkingProfile()->value,
                'status' => $question->status,
                'revision' => $question->revision->identifier,
                'created_at' => $this->timestamp($question, 'created_at'),
            ]);

        return response()->json(['project' => $project->only(['id', 'name']), 'revisions' => $revisions, 'questions' => $questions])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreQuestionRequest $request, Project $project, ProductModelCatalog $catalog, GroqPilot $pilot, ?ProjectRevision $revision = null): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        if ($revision !== null) {
            abort_unless($request->integer('revision_id') === $revision->id, 404);
            abort_unless($revision->latestIndexRun?->status === 'completed', 422, __('ui.projects.revisions.ask_unavailable'));
        }
        $key = (string) $request->validated('idempotency_key');
        $text = trim((string) $request->validated('question'));
        $modelId = (string) $request->validated('model');
        $model = $catalog->get($modelId);
        $provider = (string) $request->validated('provider', 'ollama');
        $method = (string) $request->validated('retrieval_method');
        $consent = null;
        if ($provider !== $model['provider'] || ! $catalog->enabled($modelId)) {
            throw ValidationException::withMessages(['model' => __('ui.ask.groq_errors.model_unavailable')]);
        }
        if ($provider === 'groq') {
            if (! $pilot->available($user->id, $project->id)) {
                throw ValidationException::withMessages(['provider' => __('ui.ask.groq_errors.unavailable')]);
            }
            if ($request->validated('external_consent') !== true || $request->validated('consent_version') !== GroqPilot::CONSENT_VERSION) {
                throw ValidationException::withMessages(['external_consent' => __('ui.ask.groq_errors.consent_required')]);
            }
            $consent = GroqPilot::CONSENT_VERSION;
        }
        $revisionId = $request->integer('revision_id');
        $requestHash = RepositoryQuestion::requestFingerprint($user->id, $project->id, $revisionId, $text, $model['model'], $method, $provider, $consent);
        $existing = RepositoryQuestion::query()->where('user_id', $user->id)->where('project_id', $project->id)
            ->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            $hash = $existing->requested_provider === null && $provider === 'ollama'
                ? RepositoryQuestion::requestFingerprint($user->id, $project->id, $revisionId, $text, $model['model'], $method, null, null)
                : $requestHash;
            abort_unless(hash_equals($existing->request_sha256, $hash), Response::HTTP_CONFLICT, 'This idempotency key was already used for a different question.');

            return response()->json($this->summary($existing), Response::HTTP_ACCEPTED)
                ->header('Cache-Control', 'private, no-store');
        }

        if ($method === 'smart' && config('codeatlas.ask.smart_retrieval') !== true) {
            throw ValidationException::withMessages(['retrieval_method' => __('ui.ask.smart_unavailable')]);
        }

        $revision = ProjectRevision::query()->where('project_id', $project->id)
            ->whereKey($request->integer('revision_id'))->whereHas('indexRuns', fn ($query) => $query->where('project_id', $project->id)->where('status', 'completed'))->firstOrFail();
        $fingerprint = $revision->snapshotFingerprint();
        abort_if($fingerprint === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'The selected revision has no verified immutable snapshot.');
        $metadata = json_decode((string) $revision->getRawOriginal('metadata'), true);
        $snapshot = is_array($metadata) ? ($metadata['snapshot'] ?? []) : [];
        $expectedSnapshot = 'projects/'.$project->id.'/revisions/'.$revision->id;
        abort_unless(($snapshot['path'] ?? null) === $expectedSnapshot
            && Storage::disk('repository_snapshots')->directoryExists($expectedSnapshot),
            Response::HTTP_UNPROCESSABLE_ENTITY, 'The selected repository snapshot is unavailable.');
        abort_if($text === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'The question must contain non-whitespace text.');

        try {
            $question = DB::transaction(fn (): RepositoryQuestion => RepositoryQuestion::query()->create([
                'public_id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'project_id' => $project->id,
                'project_revision_id' => $revision->id,
                'revision_fingerprint' => $fingerprint,
                'question' => $text,
                'requested_model' => $model['model'],
                'requested_provider' => $provider,
                'model_profile_version' => $consent !== null ? GroqPilot::PROFILE_VERSION : 'ollama-v1',
                'consent_version' => $consent,
                'consented_at' => $consent !== null ? now() : null,
                'retrieval_method' => $method,
                'retrieval_version' => RepositoryQuestion::configuredRetrievalVersion($method),
                'chunking_profile' => RepositoryQuestion::configuredChunkingProfile(),
                'status' => 'queued',
                'idempotency_key' => $key,
                'request_sha256' => $requestHash,
                'queued_at' => now(),
                'heartbeat_at' => now(),
            ]));
        } catch (QueryException $exception) {
            $existing = RepositoryQuestion::query()->where('user_id', $user->id)->where('project_id', $project->id)
                ->where('idempotency_key', $key)->first();
            if ($existing === null) {
                throw $exception;
            }
            abort_unless(hash_equals($existing->request_sha256, $requestHash), Response::HTTP_CONFLICT, 'This idempotency key was already used for a different question.');
            $question = $existing;
        }

        if ($question->status === 'queued' && $question->wasRecentlyCreated) {
            AnswerRepositoryQuestionJob::dispatch($question->id)->onConnection('redis')->onQueue('ask')->afterCommit();
        }

        return response()->json($this->summary($question), Response::HTTP_ACCEPTED)
            ->header('Cache-Control', 'private, no-store');
    }

    public function historicalQuestion(Project $project, ProjectRevision $revision, RepositoryQuestion $question, RecoverStaleQuestions $recovery): JsonResponse
    {
        Gate::authorize('view', $project);
        abort_unless((int) $question->project_revision_id === (int) $revision->id, 404);

        return $this->show($project, $question, $recovery);
    }

    public function show(Project $project, RepositoryQuestion $question, RecoverStaleQuestions $recovery): JsonResponse
    {
        $this->authorizeProject($project);
        $user = request()->user();
        assert($user instanceof User);
        abort_unless((int) $question->user_id === (int) $user->id && (int) $question->project_id === (int) $project->id, 404);
        $recovery->handle($user->id, $project->id);
        $question->refresh();

        $context = $question->source_context;
        $chunks = $question->source_chunks;

        return response()->json([
            ...$this->summary($question),
            'answer' => $question->answer,
            'sources' => is_array($context) ? $context : [],
            'selected_chunks' => is_array($chunks) ? $chunks : [],
            'retrieval_evidence' => $question->retrieval_evidence,
            'metrics' => [
                'estimated_prompt_tokens' => $question->estimated_prompt_tokens,
                'actual_input_tokens' => $question->actual_input_tokens,
                'actual_output_tokens' => $question->actual_output_tokens,
                'actual_total_tokens' => $question->actual_total_tokens,
                'inference_duration_ns' => $question->inference_duration_ns,
                'inference_wall_ms' => $question->inference_wall_ms,
            ],
            'completion' => ['status' => $question->completion_status, 'stop_reason' => $question->stop_reason],
            'safe_error' => $question->requested_provider === 'groq' && $question->error_code !== null
                ? __('ui.ask.groq_errors.'.$question->error_code) : $question->safe_error,
            'error_code' => $question->error_code,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function summary(RepositoryQuestion $question): array
    {
        return [
            'id' => $question->public_id,
            'question' => $question->question,
            'model' => $question->requested_model,
            'provider' => $question->requested_provider ?? 'ollama',
            'returned_model' => $question->returned_model,
            'retrieval_method' => $question->retrieval_method,
            'retrieval_version' => $question->retrievalVersion(),
            'chunking_profile' => $question->chunkingProfile()->value,
            'revision' => $question->revision->identifier,
            'revision_fingerprint' => $question->revision_fingerprint,
            'status' => $question->status,
            'created_at' => $this->timestamp($question, 'created_at'),
            'started_at' => $this->timestamp($question, 'started_at'),
            'completed_at' => $this->timestamp($question, 'completed_at'),
        ];
    }

    private function authorizeProject(Project $project): void
    {
        Gate::authorize('view', $project);
    }

    private function timestamp(RepositoryQuestion $question, string $field): ?string
    {
        $value = $question->getAttribute($field);

        return $value instanceof \DateTimeInterface ? Carbon::instance($value)->toIso8601String() : null;
    }
}
