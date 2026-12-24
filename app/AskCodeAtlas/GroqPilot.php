<?php

namespace App\AskCodeAtlas;

use App\ContextBuilding\ConservativeTokenEstimator;
use App\ContextBuilding\ContextProfile;
use App\Inference\GenerationException;
use App\Inference\GenerationResult;
use App\Inference\GroqGenerationProvider;
use App\Models\RepositoryQuestion;
use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class GroqPilot
{
    public const CONSENT_VERSION = 'groq-external-processing-v1';

    public const PROFILE_VERSION = 'groq-pilot-v1';

    public const SOURCE_BUDGET = 4096;

    public const OUTPUT_BUDGET = 1500;

    public const REQUEST_BUDGET = 7000;

    public function available(int $userId, int $projectId): bool
    {
        $key = config('services.groq.key');
        if (! config('services.groq.enabled') || ! is_string($key) || trim($key) === '') {
            return false;
        }

        return config('services.groq.allow_all') === true
            || (in_array((string) $userId, (array) config('services.groq.user_ids'), true)
                && in_array((string) $projectId, (array) config('services.groq.project_ids'), true));
    }

    public function profile(): ContextProfile
    {
        return new ContextProfile(self::SOURCE_BUDGET, self::REQUEST_BUDGET, self::OUTPUT_BUDGET, 20,
            64 + (new ConservativeTokenEstimator)->estimate(GroqGenerationProvider::SYSTEM),
            (string) config('thesis.prompt.template'), (string) config('thesis.prompt.version'), self::PROFILE_VERSION);
    }

    public function assertAuthorized(RepositoryQuestion $question): void
    {
        $current = RepositoryQuestion::query()->with(['user', 'project.owner'])->find($question->id);
        if ($current === null || $current->status !== 'running'
            || ! $this->available($current->user_id, $current->project_id)
            || ! Gate::forUser($current->user)->allows('view', $current->project)) {
            throw GroqGenerationProvider::failure('unavailable');
        }
        if ($current->requested_provider !== 'groq' || $current->model_profile_version !== self::PROFILE_VERSION
            || $current->consented_at === null || $current->consented_at->isFuture()
            || $current->consent_version !== self::CONSENT_VERSION
            || ! hash_equals($current->request_sha256, $current->fingerprint())
            || ! hash_equals($question->request_sha256, $current->request_sha256)
            || $question->revision_fingerprint !== $current->revision_fingerprint) {
            throw GroqGenerationProvider::failure('consent_required');
        }
    }

    public function inspect(#[\SensitiveParameter] string $prompt): void
    {
        // The prompt contains JSON-encoded excerpts, including escaped quotes around literal values.
        $input = str_replace('\\"', '"', $prompt);
        $known = '~-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----|\b(?:gsk_[a-zA-Z0-9]{20,}|gh[pousr]_[a-zA-Z0-9]{25,}|github_pat_[a-zA-Z0-9_]{25,}|(?:AKIA|ASIA)[A-Z0-9]{16}|xox[baprs]-[a-zA-Z0-9-]{20,}|sk-[a-zA-Z0-9_-]{24,}|AIza[a-zA-Z0-9_-]{35})\b~';
        $assignment = '~\b(?:api[_-]?key|client[_-]?secret|access[_-]?token|password|passwd)\b["\']?\s*[:=]\s*(["\'])[A-Za-z0-9_+./!@#$%^*=-]{16,}\1~i';
        if (preg_match($known, $input) !== 0 || preg_match($assignment, $input) !== 0) {
            throw GroqGenerationProvider::failure('suspected_secret');
        }
    }

    /** @param Closure():GenerationResult $send */
    public function generate(RepositoryQuestion $question, int $reserved, Closure $send): GenerationResult
    {
        if ($reserved < self::OUTPUT_BUDGET || $reserved > self::REQUEST_BUDGET) {
            throw GroqGenerationProvider::failure('context_limit');
        }
        $started = null;
        try {
            $cache = Cache::store('redis');
            $store = $cache->getStore();
            if (! $store instanceof LockProvider || (! app()->environment('testing') && ! $store instanceof RedisStore)) {
                throw GroqGenerationProvider::failure('unavailable');
            }
            // One shared mutex protects reservation and transport across all Ask workers.
            $lock = $store->lock('codeatlas:groq-generation', 180);
            if (! $lock->get()) {
                throw GroqGenerationProvider::failure('busy');
            }
            try {
                $this->assertAuthorized($question);
                if ($cache->has('codeatlas:groq-backoff')) {
                    throw GroqGenerationProvider::failure('rate_limit');
                }
                $time = now('UTC');
                $key = 'codeatlas:groq-usage:'.$time->format('Y-m-d');
                $daily = $cache->get($key, ['requests' => 0, 'tokens' => 0, 'users' => []]);
                $count = $daily['users'][$question->user_id] ?? 0;
                if ($count >= (int) config('services.groq.user_daily_requests')
                    || $daily['requests'] >= (int) config('services.groq.global_daily_requests')
                    || (int) config('services.groq.global_daily_reserved_tokens') < $daily['tokens'] + $reserved) {
                    throw GroqGenerationProvider::failure('quota');
                }
                $daily['users'][$question->user_id] = $count + 1;
                $daily['requests']++;
                $daily['tokens'] += $reserved;
                if (! $cache->put($key, $daily, $time->copy()->addDay()->startOfDay()->addMinutes(5))) {
                    throw GroqGenerationProvider::failure('unavailable');
                }

                $started = hrtime(true);

                return $send();
            } catch (GenerationException $error) {
                $retry = $error->providerMetadata['retry_after'] ?? null;
                if (is_int($retry)) {
                    $cache->put('codeatlas:groq-backoff', true, $retry);
                }
                throw $error;
            } finally {
                $lock->release();
            }
        } catch (GenerationException $error) {
            throw $error;
        } catch (Throwable) {
            // If quota storage cannot be used, no unmetered retry is permitted.
            throw GroqGenerationProvider::failure('unavailable', $started === null ? null : (hrtime(true) - $started) / 1e6);
        }
    }
}
