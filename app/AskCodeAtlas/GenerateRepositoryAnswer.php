<?php

namespace App\AskCodeAtlas;

use App\ContextBuilding\BuildContext;
use App\ContextBuilding\ContextProfile;
use App\Inference\GenerationException;
use App\Inference\GenerationProviderResolver;
use App\Inference\GenerationRequest;
use App\Inference\GenerationResult;
use InvalidArgumentException;

final readonly class GenerateRepositoryAnswer
{
    public function __construct(
        private BuildContext $builder,
        private ProductModelCatalog $catalog,
        private GenerationProviderResolver $providers,
    ) {}

    /** @return array{context:array<string,mixed>,result:GenerationResult|null,error:GenerationException|null} */
    public function handle(int $revisionId, #[\SensitiveParameter] string $question, string $method, string $modelId): array
    {
        $model = $this->catalog->get($modelId);
        $provider = $this->providers->resolve($model['provider']);
        $profile = ContextProfile::fromThesis();
        $context = $this->builder->buildForProfile($revisionId, $question, $method, $model['model'], $profile);

        // Existing deployments supply these values through the thesis keys. The catalog controls model eligibility.
        $options = [];
        foreach ($model['generation_options'] as $key) {
            $value = config('thesis.generation.'.$key);
            if (! is_int($value) && ! is_float($value)) {
                throw new InvalidArgumentException('Invalid Ask AI generation configuration.');
            }
            $options[$key] = $value;
        }
        $timeout = config('thesis.inference.timeout_seconds');
        $connectTimeout = config('thesis.inference.connect_timeout_seconds');
        if (! is_int($timeout) || ! is_int($connectTimeout)) {
            throw new InvalidArgumentException('Invalid Ask AI timeouts.');
        }
        $request = new GenerationRequest($model['model'], $context['prompt'], $profile->maxOutputTokens,
            $profile->contextWindow, $options, $timeout, $connectTimeout,
            (int) config('services.'.$model['provider'].'.interactive_lock_wait_seconds', 15));
        try {
            return ['context' => $context, 'result' => $provider->generate($request), 'error' => null];
        } catch (GenerationException $failure) {
            return ['context' => $context, 'result' => null, 'error' => $failure];
        }
    }
}
