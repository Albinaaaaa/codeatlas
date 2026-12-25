<?php

namespace App\AskCodeAtlas;

use App\CodeRetrieval\ProductKeywordRetrieval;
use App\CodeRetrieval\SmartRetrieval;
use App\ContextBuilding\BuildContext;
use App\ContextBuilding\ContextBudgetExceeded;
use App\ContextBuilding\ContextProfile;
use App\Inference\GenerationException;
use App\Inference\GenerationProviderResolver;
use App\Inference\GenerationRequest;
use App\Inference\GenerationResult;
use App\Inference\GroqGenerationProvider;
use App\Models\RepositoryQuestion;
use InvalidArgumentException;

final readonly class GenerateRepositoryAnswer
{
    public function __construct(
        private BuildContext $builder,
        private ProductModelCatalog $catalog,
        private GenerationProviderResolver $providers,
        private GroqPilot $pilot,
        private ProductKeywordRetrieval $keywordV2,
        private SmartRetrieval $smart,
    ) {}

    /** @return array{context:array<string,mixed>,evidence:array<string,mixed>|null,result:GenerationResult|null,error:GenerationException|null} */
    public function handle(RepositoryQuestion $question): array
    {
        $providerId = $question->requested_provider ?? 'ollama';
        $cloud = $providerId === 'groq';
        try {
            $model = $this->catalog->get($question->requested_model);
            $supported = $model['provider'] === $providerId && $this->catalog->enabled($question->requested_model);
        } catch (InvalidArgumentException) {
            $supported = false;
        }
        if (! $supported || ! isset($model) || ($cloud && $model['model'] !== $question->requested_model)) {
            if ($cloud) {
                throw GroqGenerationProvider::failure('model_unavailable');
            }
            throw new InvalidArgumentException('The selected model is unavailable.');
        }
        $provider = $this->providers->resolve($providerId);
        if ($cloud) {
            $this->pilot->assertAuthorized($question);
        }
        $profile = $cloud ? $this->pilot->profile() : ContextProfile::fromThesis();
        $smart = null;
        if ($question->retrieval_method === 'smart') {
            if ($question->retrievalVersion() !== SmartRetrieval::VERSION) {
                throw new InvalidArgumentException('Unsupported Smart Retrieval version.');
            }
            $smart = $this->smart->search($question->project_revision_id, $question->question, $question->chunkingProfile());
        }
        try {
            $context = $this->builder->buildForProfile($question->project_revision_id, $question->question,
                $question->retrieval_method, $model['model'], $profile,
                keywordOverride: $question->retrievalVersion() === 2 ? $this->keywordV2 : null,
                chunkingProfile: $question->chunkingProfile(), preparedCandidates: $smart?->candidates);
        } catch (ContextBudgetExceeded $failure) {
            throw $cloud ? GroqGenerationProvider::failure('context_limit') : $failure;
        }
        if ($context['revision_fingerprint'] !== $question->revision_fingerprint
            || $context['revision_id'] !== $question->project_revision_id || $context['question'] !== $question->question) {
            throw new InvalidArgumentException('Inference provenance did not match the selected repository revision.');
        }
        $evidence = $smart?->assess($context['selected_chunks']);
        if ($evidence !== null && $evidence['status'] !== 'sufficient') {
            return ['context' => $context, 'evidence' => $evidence, 'result' => null, 'error' => null];
        }

        // Existing deployments supply these values through the thesis keys. The catalog controls model eligibility.
        $options = [];
        foreach ($cloud ? [] : $model['generation_options'] as $key) {
            $value = config('thesis.generation.'.$key);
            if (! is_int($value) && ! is_float($value)) {
                throw new InvalidArgumentException('Invalid Ask AI generation configuration.');
            }
            $options[$key] = $value;
        }
        $timeout = $cloud ? config('services.groq.timeout_seconds') : config('thesis.inference.timeout_seconds');
        $connectTimeout = $cloud ? config('services.groq.connect_timeout_seconds') : config('thesis.inference.connect_timeout_seconds');
        if (! is_int($timeout) || ! is_int($connectTimeout)) {
            throw new InvalidArgumentException('Invalid Ask AI timeouts.');
        }
        if ($cloud && ($timeout < 1 || $timeout > 120 || $connectTimeout < 1 || $connectTimeout > min(15, $timeout))) {
            throw GroqGenerationProvider::failure('unavailable');
        }
        $request = new GenerationRequest($model['model'], $context['prompt'], $profile->maxOutputTokens,
            $profile->contextWindow, $options, $timeout, $connectTimeout,
            $cloud ? null : (int) config('services.ollama.interactive_lock_wait_seconds', 15));
        if ($cloud) {
            $this->pilot->inspect($request->prompt);
        }
        try {
            if ($cloud) {
                $result = $this->pilot->generate($question, $context['token_usage']['total_reserved_tokens'],
                    fn (): GenerationResult => $provider->generate($request));
            } else {
                $result = $provider->generate($request);
            }

            return ['context' => $context, 'evidence' => $evidence, 'result' => $result, 'error' => null];
        } catch (GenerationException $failure) {
            return ['context' => $context, 'evidence' => $evidence, 'result' => null, 'error' => $failure];
        }
    }
}
