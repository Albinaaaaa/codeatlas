<?php

namespace App\Http\Controllers;

use App\Actions\Projects\GitHubAuthorization;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class GitHubAuthorizationController extends Controller
{
    public function start(Project $project, GitHubAuthorization $authorization): Response
    {
        $url = $authorization->start($project);

        return $url === null
            ? to_route('projects.show', $project)->with('github_project', $project->id)
            : Inertia::location($url);
    }

    public function callback(GitHubAuthorization $authorization): Response
    {
        $project = $authorization->finish();
        $redirect = $project === null
            ? to_route('projects.index')->with('github_invalid', true)
            : to_route('projects.show', $project);

        return $redirect->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function select(Request $request, Project $project, string $operation, GitHubAuthorization $authorization): JsonResponse
    {
        $fields = ['installation_id' => ['required', 'integer:strict', 'min:1']];
        if ($operation !== 'repositories') {
            $fields['repository_id'] = ['required', 'integer:strict', 'min:1'];
        }
        if ($operation === 'confirm') {
            $fields['branch'] = ['required', 'string', 'max:1024', 'not_regex:~[\x00-\x20\x7f*?]|\.\.|^\.?$~'];
        }
        $input = $request->all();
        if (array_diff_key($input, $fields) !== [] || Validator::make($input, $fields)->fails()) {
            return response()->json(['error' => 'invalid'], 422);
        }

        try {
            $result = $authorization->select($project, $input['installation_id'], $input['repository_id'] ?? null, $input['branch'] ?? null);

            return response()->json($result)->header('Cache-Control', 'no-store');
        } catch (RuntimeException $e) {
            $status = match ($e->getCode()) {
                403, 404, 409, 410, 413, 429 => $e->getCode(),
                301, 302, 422 => 404,
                default => 502,
            };

            return response()->json(['error' => 'github'], $status);
        }
    }

    public function cancel(Project $project, GitHubAuthorization $authorization): Response
    {
        $authorization->cancel($project);

        return response()->noContent();
    }
}
