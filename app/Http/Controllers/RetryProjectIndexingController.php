<?php

namespace App\Http\Controllers;

use App\Actions\Projects\RetryProjectIndexing;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class RetryProjectIndexingController extends Controller
{
    public function __invoke(Request $request, Project $project, RetryProjectIndexing $retry): JsonResponse
    {
        Gate::authorize('update', $project);
        $request->validate(['revision_id' => ['required', 'integer', 'min:1'], 'run_id' => ['required', 'integer', 'min:1']]);

        $state = $retry->handle($project, $request->integer('revision_id'), $request->integer('run_id'));

        return response()->json([
            'state' => $state,
            'message' => __("ui.projects.scan.retry_{$state}"),
        ], match ($state) {
            'accepted' => 202,
            'unavailable' => 422,
            'dispatch_failed' => 503,
            default => 409,
        });
    }
}
