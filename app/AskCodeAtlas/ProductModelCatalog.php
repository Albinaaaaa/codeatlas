<?php

namespace App\AskCodeAtlas;

use App\ContextBuilding\ContextProfile;
use InvalidArgumentException;

/**
 * @phpstan-type ModelEntry array{provider:string,model:string,name:string,description_key?:string,parameter_count?:int,native_context?:int,native_output?:int,preview?:bool}
 * @phpstan-type CatalogEntry array{provider:string,model:string,name:string,description_key:string,execution:string,generation_options:list<string>,parameter_count?:int,native_context?:int,native_output?:int,preview?:bool}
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
        if (! is_string($id) || ($this->models()[$id]['provider'] ?? null) !== 'ollama') {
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
    public function publicEntries(bool $cloudAvailable): array
    {
        $local = ContextProfile::fromThesis();
        $entries = [];
        foreach ($this->ids() as $id) {
            $model = $this->get($id);
            $isCloud = $model['provider'] === 'groq';
            if ($isCloud && ! $cloudAvailable) {
                continue;
            }
            $entries[] = [
                'id' => $id,
                ...$model,
                'parameter_count' => $model['parameter_count'] ?? null,
                'capabilities' => $isCloud ? ['text', 'reasoning'] : ['text'],
                'available' => $this->enabled($id),
                'configured_limits' => [
                    'context_window_tokens' => $isCloud ? GroqPilot::REQUEST_BUDGET : $local->contextWindow,
                    'source_context_tokens' => $isCloud ? GroqPilot::SOURCE_BUDGET : $local->sourceBudget,
                    'max_output_tokens' => $isCloud ? GroqPilot::OUTPUT_BUDGET : $local->maxOutputTokens,
                ],
            ];
        }

        return $entries;
    }

    public function enabled(string $id): bool
    {
        $model = $this->get($id);

        return ! ($model['preview'] ?? false) || config('services.groq.preview_enabled') === true;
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
            if ($model['provider'] === 'groq') {
                if ($id !== $model['model'] || ! is_string($model['description_key'] ?? null)
                    || ! is_int($model['parameter_count'] ?? null) || ! is_int($model['native_context'] ?? null)
                    || ! is_int($model['native_output'] ?? null) || ! is_bool($model['preview'] ?? null)) {
                    throw new InvalidArgumentException('Invalid Groq model configuration.');
                }
                $validated[$id] += [
                    'description_key' => $model['description_key'], 'parameter_count' => $model['parameter_count'],
                    'native_context' => $model['native_context'], 'native_output' => $model['native_output'],
                    'preview' => $model['preview'],
                ];
            }
        }

        return $validated;
    }
}
