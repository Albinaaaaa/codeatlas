<?php

namespace App\Http\Controllers;

use App\Actions\Projects\DescribeProjectRevision;
use App\Models\IndexRun;
use App\Models\IndexRunStep;
use App\Models\Project;
use App\Models\ProjectRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class ProjectRevisionController extends Controller
{
    public function index(Request $request, Project $project, DescribeProjectRevision $describe): Response
    {
        Gate::authorize('view', $project);
        $page = $this->page($request);
        $active = $project->pinnedRevisionId() ?? $project->activeIndexRun()?->project_revision_id;
        $connected = $project->connectedSources()->pluck('id')->all();
        $github = $project->githubSource()?->getAttribute('metadata') ?? [];
        $revisions = $project->revisions()->with(['source', 'latestIndexRun.steps', 'lastSuccessfulIndexRun'])
            ->latest('created_at')->latest('id')->simplePaginate(12, page: $page);
        $revisions->through(function (ProjectRevision $revision) use ($describe, $active, $connected, $project, $github) {
            $latest = $revision->latestIndexRun;
            $successful = $revision->lastSuccessfulIndexRun;
            $stats = $successful?->getAttribute('statistics') ?? [];
            $fileCount = $revision->getAttribute('metadata')['snapshot']['file_count'] ?? null;
            $isCurrentGitHub = ($github['revision_id'] ?? null) === $revision->id;

            return [
                'id' => $revision->id,
                'identifier' => $revision->identifier,
                'created_at' => $revision->created_at?->toISOString(),
                'source_type' => $revision->source->type,
                'source_name' => $isCurrentGitHub ? $github['full_name'] : $describe->sourceName($revision),
                'active' => $active === $revision->id,
                'source_connected' => in_array($revision->project_source_id, $connected, true),
                'file_count' => is_int($fileCount) ? $fileCount : null,
                'latest_attempt' => $latest ? $describe->attempt($latest) : null,
                'last_success' => $successful ? $describe->attempt($successful) : null,
                'statistics' => array_filter(array_intersect_key($stats, array_flip(['laravel_models', 'laravel_routes', 'database_tables'])), is_int(...)),
                'commits' => $describe->provenance($revision),
                'current_sha' => $isCurrentGitHub ? $github['sha'] : null,
                'current_branch' => $isCurrentGitHub ? $github['branch'] : null,
                'analysis_url' => route('projects.revisions.show', [$project, $revision]),
                'attempts_url' => route('projects.revisions.attempts', [$project, $revision]),
            ];
        });

        return Inertia::render('projects/revisions', ['project' => $project->only(['id', 'name']), 'revisions' => $revisions]);
    }

    public function attempts(Request $request, Project $project, ProjectRevision $revision, DescribeProjectRevision $describe): JsonResponse
    {
        Gate::authorize('view', $project);
        $attempts = $revision->indexRuns()->where('project_id', $project->id)->with('steps')
            ->latest('id')->simplePaginate(10, page: $this->page($request));
        $attempts->through(fn (IndexRun $run) => [
            ...$describe->attempt($run),
            'stages' => $run->steps->sortBy('id')->map(fn (IndexRunStep $step) => [
                'name' => $step->name,
                'status' => $step->status,
            ])->values()->all(),
        ]);

        return response()->json($attempts)->header('Cache-Control', 'private, no-store');
    }

    private function page(Request $request): int
    {
        $page = $request->query('page', '1');
        abort_unless(is_string($page) && preg_match('/\A[1-9][0-9]{0,5}\z/', $page), 404);

        return (int) $page;
    }
}
