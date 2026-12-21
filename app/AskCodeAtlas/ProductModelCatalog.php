<?php

namespace App\AskCodeAtlas;

use App\ContextBuilding\ContextProfile;
use InvalidArgumentException;

/**
 * @phpstan-type ModelEntry array{provider:string,model:string,name:string}
 * @phpstan-type CatalogEntry array{provider:string,model:string,name:string,execution:string,description_key:string,generation_options:list<string>}
 */
final class ProductModelCatalog
{
    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->models());
    }

    public function defaultId(): string
    {
        $id = config('ai.default_model');
        if (! is_string($id) || ! isset($this->models()[$id])) {
            throw new InvalidArgumentException('The default Ask AI model must be in the product catalog.');
        }

        return $id;
    }

    /** @return CatalogEntry */
    public function get(string $id): array
    {
        $model = $this->models()[$id] ?? throw new InvalidArgumentException('Unknown Ask AI model.');
        $provider = config('ai.providers.'.$model['provider']);
        if (! is_array($provider) || ! is_string($provider['execution'] ?? null)
            || ! is_string($provider['description_key'] ?? null)
            || ! is_array($provider['generation_options'] ?? null) || ! array_is_list($provider['generation_options'])
            || array_filter($provider['generation_options'], is_string(...)) !== $provider['generation_options']) {
            throw new InvalidArgumentException('Invalid Ask AI provider configuration.');
        }

        return $model + [
            'execution' => $provider['execution'], 'description_key' => $provider['description_key'],
            'generation_options' => $provider['generation_options'],
        ];
    }

    /** @return list<array<string,mixed>> */
    public function publicEntries(): array
    {
        $profile = ContextProfile::fromThesis();
        $entries = [];
        foreach ($this->ids() as $id) {
            $entries[] = [
                'id' => $id,
                ...$this->get($id),
                'parameter_count' => null,
                'configured_limits' => [
                    'context_window_tokens' => $profile->contextWindow,
                    'source_context_tokens' => $profile->sourceBudget,
                    'max_output_tokens' => $profile->maxOutputTokens,
                ],
            ];
        }

        return $entries;
    }

    /** @return array<string,ModelEntry> */
    private function models(): array
    {
        $models = config('ai.models');
        if (! is_array($models) || $models === []) {
            throw new InvalidArgumentException('Configure at least one Ask AI model.');
        }
        $validated = [];
        foreach ($models as $id => $model) {
            if (! is_string($id) || trim($id) === '' || ! is_array($model)
                || ! is_string($model['provider'] ?? null) || trim($model['provider']) === ''
                || ! is_string($model['model'] ?? null) || trim($model['model']) === ''
                || ! is_string($model['name'] ?? null) || trim($model['name']) === '') {
                throw new InvalidArgumentException('Invalid Ask AI model configuration.');
            }
            $validated[$id] = ['provider' => $model['provider'], 'model' => $model['model'], 'name' => $model['name']];
        }

        return $validated;
    }
}
