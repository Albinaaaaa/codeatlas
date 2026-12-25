<?php

namespace App\Http\Controllers\AskCodeAtlas;

use App\Actions\Projects\DescribeProjectRevision;
use App\AskCodeAtlas\GroqPilot;
use App\AskCodeAtlas\ProductModelCatalog;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\RepositoryQuestion;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class AskPageController extends Controller
{
    public function __invoke(Project $project, DescribeProjectRevision $describe, ProductModelCatalog $catalog, GroqPilot $pilot, ?ProjectRevision $revision = null): Response
    {
        Gate::authorize('view', $project);
        $user = request()->user();
        assert($user instanceof User);
        $cloudAvailable = $pilot->available($user->id, $project->id);

        $methods = config('thesis.methods', []);
        if (config('codeatlas.ask.smart_retrieval') === true) {
            $methods[] = 'smart';
        }
        $defaultMethod = config('codeatlas.ask.default_retrieval_method');
        if (! is_string($defaultMethod) || ! in_array($defaultMethod, $methods, true)) {
            throw new LogicException('The Ask CodeAtlas default retrieval method must be supported.');
        }

        return Inertia::render('projects/ask/index', [
            'project' => $project->only(['id', 'name']),
            'viewedRevision' => $revision ? [
                'id' => $revision->id,
                'identifier' => $revision->identifier,
                'analysis_url' => route('projects.revisions.show', [$project, $revision]),
                'ask_available' => $revision->latestIndexRun?->status === 'completed' && $describe->hasSnapshot($revision),
            ] : null,
            'configuration' => [
                'models' => $catalog->publicEntries($cloudAvailable),
                'groq_available' => $cloudAvailable,
                'consent_version' => $cloudAvailable ? GroqPilot::CONSENT_VERSION : null,
                'default_model' => $catalog->defaultId(),
                'methods' => $methods,
                'default_retrieval_method' => $defaultMethod,
                'keyword_retrieval_version' => RepositoryQuestion::configuredRetrievalVersion('keyword'),
                'chunking_profile' => RepositoryQuestion::configuredChunkingProfile()->value,
            ],
            'endpoints' => [
                'history' => $revision ? route('projects.revisions.ask.history', [$project, $revision]) : route('projects.ask.history', $project),
                'store' => $revision ? route('projects.revisions.ask.store', [$project, $revision]) : route('projects.ask.store', $project),
                'detail' => $revision ? route('projects.revisions.ask.show', [$project, $revision, '__QUESTION__']) : route('projects.ask.show', [$project, '__QUESTION__']),
            ],
        ]);
    }
}
