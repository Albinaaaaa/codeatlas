<?php

namespace App\Http\Controllers;

use App\Actions\Projects\GitHubAuthorization;
use App\Models\Project;
use Inertia\Inertia;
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
}
