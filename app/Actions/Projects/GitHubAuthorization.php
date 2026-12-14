<?php

namespace App\Actions\Projects;

use App\GitHub\GitHubApp;
use App\GitHub\GitHubArchive;
use App\Models\Project;
use App\ProjectSources\GitHubRepositorySource;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use SensitiveParameter;

final class GitHubAuthorization
{
    public function __construct(private GitHubApp $app, private Request $request) {}

    private function key(string $suffix): string
    {
        $binding = implode(':', [$this->request->user()?->getAuthIdentifier(), $this->request->session()->getId(),
            config('services.github.id'), config('services.github.client_id')]);

        return 'github:'.hash('sha256', $binding.':'.$suffix);
    }

    public function start(Project $project, bool $sync = false): ?string
    {
        $source = $sync ? $project->githubSource() : null;
        if (! $this->app->available() || ($sync ? ! $source : $project->connectedSources()->exists())) {
            return null;
        }

        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $this->cancel($project);
        Cache::put($this->key("pending:{$project->id}"), hash('sha256', $state), 600);
        $stored = Cache::put($this->key($state), Crypt::encryptString(json_encode([
            'sync' => $source ? GitHubRepositorySource::binding($source) : null,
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
        if (! $project || ! Gate::allows('update', $project) || (isset($context['sync']) ? ! $this->matches($project, $context['sync']) : $project->connectedSources()->exists())
            || Cache::get($this->key("pending:{$project->id}")) !== hash('sha256', $state)) {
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

        $result['sync'] = $context['sync'] ?? null;
        $stored = Cache::lock($this->key("lock:{$project->id}"), 5)->get(function () use ($project, $state, $result) {
            $pending = $this->key("pending:{$project->id}");
            if (Cache::get($pending) !== hash('sha256', $state)) {
                return false;
            }
            Cache::forget($pending);
            $result['expires_at'] ??= now()->timestamp + 600;
            if ($result['expires_at'] <= now()->timestamp) {
                return false;
            }
            $result['binding'] = $this->key("context:{$project->id}");

            return $this->store($result);
        });
        if (! $stored) {
            return null;
        }
        $this->request->session()->flash(isset($result['sync']) ? 'github_sync' : 'github_project', $project->id);

        return $project;
    }

    /** @param array<string,mixed> $context */
    private function store(#[SensitiveParameter] array $context): bool
    {
        $context['version'] = bin2hex(random_bytes(16));
        $payload = Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR));

        return Cache::put($context['binding'], $payload, now()->setTimestamp($context['expires_at']));
    }

    /** @return array<string,mixed>|null */
    private function context(Project $project): ?array
    {
        $key = $this->key("context:{$project->id}");
        $payload = Cache::get($key);
        if (! is_string($payload)) {
            return null;
        }
        try {
            $context = json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        return ($context['binding'] ?? null) === $key && $context['expires_at'] > now()->timestamp ? $context : null;
    }

    public function cancel(Project $project): void
    {
        Cache::lock($this->key("lock:{$project->id}"), 5)->block(2, function () use ($project) {
            Cache::forget($this->key("pending:{$project->id}"));
            Cache::forget($this->key("context:{$project->id}"));
        });
    }

    private function ensureNoSource(Project $project): void
    {
        if ($project->connectedSources()->exists()) {
            throw new RuntimeException('Source conflict.', 409);
        }
    }

    /** @return array<string,mixed> */
    public function select(Project $project, int $installationId, ?int $repositoryId, ?string $branch): array
    {
        $this->ensureNoSource($project);
        $context = $this->context($project);
        if (! $this->app->available() || ! isset($context['token']) || isset($context['sync'])) {
            throw new RuntimeException('Authorization expired.', 410);
        }
        if (! in_array($installationId, array_column($context['installations'], 'id'), true)) {
            throw new RuntimeException('Unknown installation.', 404);
        }
        if ($branch !== null && (($context['choice']['installation_id'] ?? null) !== $installationId
            || $context['choice']['repository_id'] !== $repositoryId
            || ! in_array($branch, $context['choice']['branches'], true))) {
            throw new RuntimeException('Unknown branch.', 404);
        }

        $token = $context['token'];
        try {
            $repositories = $this->repositories($token, $installationId, $repositoryId);
            if ($repositoryId === null) {
                $result = ['repositories' => $repositories];
            } elseif ($repositories === []) {
                throw new RuntimeException('Repository unavailable.', 404);
            } elseif ($branch === null) {
                $repo = $repositories[0];
                $branches = $this->app->branches($token, $repo['owner'], $repo['name']);
                unset($context['selection']);
                $context['choice'] = ['installation_id' => $installationId, 'repository_id' => $repositoryId, 'branches' => $branches];
                $result = ['repository' => $repo, 'branches' => $branches];
            } else {
                $repo = $repositories[0];
                $sha = $this->app->resolve($token, $repo['owner'], $repo['name'], $branch);
                unset($context['choice']);
                $context['selection'] = [
                    'project_id' => $project->id, 'github_user_id' => $context['user_id'],
                    'installation_id' => $installationId, 'repository_id' => $repositoryId,
                    'owner' => $repo['owner'], 'name' => $repo['name'], 'full_name' => $repo['full_name'],
                    'visibility' => $repo['visibility'], 'branch' => $branch, 'sha' => $sha,
                    'validated_at' => now()->toIso8601String(),
                ];
                $result = ['selection' => $context['selection']];
            }
        } catch (RuntimeException $e) {
            if ($e->getCode() === 401) {
                Cache::lock($this->key("lock:{$project->id}"), 5)->block(2, function () use ($project, $context) {
                    if (($this->context($project)['version'] ?? null) === $context['version']) {
                        Cache::forget($context['binding']);
                    }
                });
                throw new RuntimeException('Authorization revoked.', 410);
            }
            throw $e;
        }

        // An API call can outlive the grant, cancellation or a newer OAuth callback.
        Cache::lock($this->key("lock:{$project->id}"), 5)->block(2, function () use ($project, $context, $repositoryId) {
            if (($this->context($project)['version'] ?? null) !== $context['version']) {
                throw new RuntimeException('Authorization expired.', 410);
            }
            if (isset($context['selection'])) {
                $this->ensureNoSource($project);
            }
            if ($repositoryId !== null && ! $this->store($context)) {
                throw new RuntimeException('Cannot save selection.');
            }
        });

        return $result;
    }

    /** @return array<int,array<string,mixed>> */
    private function repositories(#[SensitiveParameter] string $token, int $installationId, ?int $repositoryId, ?float $deadline = null): array
    {
        $installation = array_find($this->app->installations($token, $deadline), fn ($item) => $item['id'] === $installationId);
        if ($installation === null) {
            throw new RuntimeException('Installation unavailable.', 404);
        }

        return $this->app->repositories($token, $installation, $repositoryId, $deadline);
    }

    private function matches(Project $project, string $binding): bool
    {
        $source = $project->githubSource();

        return $source && GitHubRepositorySource::binding($source) === $binding && (string) $source->getAttribute('metadata')['app_id'] === (string) config('services.github.id');
    }

    /** @return array<string,string> */
    public function import(Project $project, ?string $id, GitHubArchive $archive, GitHubRepositorySource $source): array
    {
        $lock = Cache::lock("github:import:{$project->id}", 90);
        if (! $lock->get()) {
            throw new RuntimeException('Import busy.', 409);
        }
        try {
            $context = $this->context($project);
            $sync = $id === null;
            $binding = null;
            if ($sync) {
                $active = $project->githubSource();
                if (! $active) {
                    throw new RuntimeException('No GitHub source.', 409);
                }
                $binding = $context['sync'] ?? null;
                if (! $binding || ! $this->matches($project, $binding) || ! isset($context['token'])) {
                    throw new RuntimeException('Authorization required.', 410);
                }
                $selection = $active->getAttribute('metadata') + ['project_id' => $project->id];
                $id = $context['version'];
            } else {
                $this->ensureNoSource($project);
                $selection = isset($context['sync']) ? null : ($context['selection'] ?? null);
            }
            if (! $this->app->available() || ! $selection || $selection['project_id'] !== $project->id || ! hash_equals($context['version'], $id)) {
                throw new RuntimeException('Selection expired.', 410);
            }
            $deadline = microtime(true) + min(45, config('codeatlas.github_import.seconds'), $context['expires_at'] - now()->timestamp);
            $verify = function () use ($project, $id, $deadline) {
                if (($this->context($project)['version'] ?? null) !== $id) {
                    throw new RuntimeException('Selection expired.', 410);
                }
                GitHubArchive::remaining($deadline);
            };
            $repo = function () use ($selection, $context, $deadline, $verify) {
                $verify();
                $current = $this->repositories($context['token'], $selection['installation_id'], $selection['repository_id'], $deadline);
                $verify();

                return $current[0] ?? throw new RuntimeException('Access removed.', 404);
            };
            $fresh = $repo();
            $name = $fresh['full_name'];
            $previous = $selection['sha'];
            if ($sync) {
                $selection['previous_sha'] = $previous;
                $selection['sha'] = $this->app->resolve($context['token'], $fresh['owner'], $fresh['name'], $selection['branch'], $deadline);
                if ($selection['sha'] === $previous) {
                    Cache::lock($this->key("lock:{$project->id}"), 60)->block(2, fn () => $source->checked($project, $binding, $previous, $fresh, $verify));

                    return ['status' => 'up_to_date', 'sha' => $previous];
                }
                if ($project->indexRuns()->whereIn('status', ['pending', 'running'])->exists()) {
                    throw new RuntimeException('Indexing in progress.', 409);
                }
            }
            $created = false;
            $archive->stage($project, $context['token'], $name, $selection['sha'], $deadline, function ($tree, $manifest, $excluded) use (&$created, $binding, $project, $selection, $repo, $name, $verify, $source, $context) {
                $fresh = $repo();
                if ($fresh['full_name'] !== $name) {
                    throw new RuntimeException('Repository moved during import.', 404);
                }
                Cache::lock($this->key("lock:{$project->id}"), 60)->block(2, function () use (&$created, $binding, $project, $selection, $fresh, $tree, $manifest, $excluded, $verify, $source, $context) {
                    $created = $source->publish($project, $fresh + $selection, $tree, $manifest, $excluded, $verify, $binding);
                    if ($binding === null) {
                        Cache::forget($context['binding']);
                    }
                });
            });

            return ['status' => $created ? 'updated' : 'reused', 'previous' => $previous, 'sha' => $selection['sha']];
        } catch (RuntimeException $e) {
            if ($e->getCode() === 401) {
                Cache::lock($this->key("lock:{$project->id}"), 5)->block(2, function () use ($project, $id) {
                    if (($this->context($project)['version'] ?? null) === $id) {
                        Cache::forget($this->key("context:{$project->id}"));
                    }
                });
                throw new RuntimeException('Authorization revoked.', 410);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function syncResume(Project $project): ?string
    {
        if ($this->request->session()->get('github_sync') !== $project->id) {
            return null;
        }

        return $this->context($project)['error'] ?? 'ready';
    }

    /** @return array<string,mixed> */
    public function picker(Project $project): array
    {
        $available = ! $project->getAttribute('connected_sources_exists') && $this->app->available();
        $context = $available ? $this->context($project) : null;
        if (isset($context['sync'])) {
            $context = null;
        }
        if (isset($context['selection'])) {
            $context['selection']['selection_id'] = $context['version'];
        }

        return [
            'start' => $available ? route('projects.github.start', $project) : null,
            'install' => $available ? 'https://github.com/apps/'.config('services.github.slug').'/installations/new' : null,
            'base' => url("/projects/{$project->id}/github"),
            'result' => $context === null ? null : array_intersect_key($context, array_flip(['error', 'login', 'installations', 'selection', 'expires_at'])),
            'open' => $this->request->session()->get('github_project') === $project->id,
        ];
    }
}
