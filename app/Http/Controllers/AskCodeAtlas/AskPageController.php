<?php

namespace App\Http\Controllers\AskCodeAtlas;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class AskPageController extends Controller
{
    public function __invoke(Project $project): Response
    {
        Gate::authorize('view', $project);

        $methods = config('thesis.methods', []);
        $defaultMethod = config('codeatlas.ask.default_retrieval_method');
        if (! is_string($defaultMethod) || ! in_array($defaultMethod, $methods, true)) {
            throw new LogicException('The Ask CodeAtlas default retrieval method must be supported.');
        }

        return Inertia::render('projects/ask/index', [
            'project' => $project->only(['id', 'name']),
            'configuration' => [
                'models' => config('thesis.models'),
                'methods' => $methods,
                'default_retrieval_method' => $defaultMethod,
            ],
            'endpoints' => [
                'history' => route('projects.ask.history', $project),
                'store' => route('projects.ask.store', $project),
                'detail' => route('projects.ask.show', [$project, '__QUESTION__']),
            ],
        ]);
    }
}
