<?php

namespace App\Actions\Projects;

use App\GitHub\GitHubApp;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class GitHubAuthorization
{
    public function __construct(private GitHubApp $app, private Request $request) {}

    private function key(string $suffix): string
    {
        $binding = $this->request->user()?->getAuthIdentifier().':'.$this->request->session()->getId();

        return 'github:'.hash('sha256', $binding.':'.$suffix);
    }

    public function start(Project $project): ?string
    {
        if (! $this->app->available() || $project->connectedSources()->exists()) {
            return null;
        }

        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        Cache::forget($this->key("result:{$project->id}"));
        $stored = Cache::put($this->key($state), Crypt::encryptString(json_encode([
            'project' => $project->id, 'verifier' => $verifier,
        ], JSON_THROW_ON_ERROR)), 600);

        return $stored ? $this->app->authorizeUrl($state, $verifier) : null;
    }

    public function finish(): ?Project
    {
        $state = $this->request->query('state');
        if (! is_string($state) || ! preg_match('/^[a-f0-9]{64}$/D', $state)) {
            return null;
        }

        $key = $this->key($state);
        // Cache pull alone is not atomic across concurrent callbacks.
        $payload = Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key));
        if (! is_string($payload)) {
            return null;
        }

        $context = json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        $project = Project::find($context['project']);
        if (! $project || ! Gate::allows('update', $project) || $project->connectedSources()->exists()) {
            return null;
        }

        $code = $this->request->query('code');
        $result = ['error' => 'failed'];
        if ($this->request->query('error') === 'access_denied') {
            $result = ['error' => 'denied'];
        } elseif (! $this->request->has('error') && is_string($code) && $code !== '' && $this->app->available()) {
            try {
                $result = $this->app->discover($code, $context['verifier']);
            } catch (RuntimeException $e) {
                $result = ['error' => in_array($e->getCode(), [403, 429], true) ? 'limited' : 'failed'];
            }
        }

        Cache::put($this->key("result:{$project->id}"), $result, 600);
        $this->request->session()->flash('github_project', $project->id);

        return $project;
    }

    /** @return array<string,mixed> */
    public function picker(Project $project): array
    {
        $available = $this->app->available() && ! $project->getAttribute('connected_sources_exists');

        return [
            'start' => $available ? route('projects.github.start', $project) : null,
            'install' => $available ? 'https://github.com/apps/'.config('services.github.slug').'/installations/new' : null,
            'result' => $available ? Cache::get($this->key("result:{$project->id}")) : null,
            'open' => $this->request->session()->get('github_project') === $project->id,
        ];
    }
}
