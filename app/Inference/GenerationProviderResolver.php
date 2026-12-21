<?php

namespace App\Inference;

use InvalidArgumentException;

final readonly class GenerationProviderResolver
{
    public function __construct(private OllamaGenerationProvider $ollama) {}

    public function resolve(string $providerId): GenerationProvider
    {
        return match ($providerId) {
            'ollama' => $this->ollama,
            default => throw new InvalidArgumentException('Unsupported generation provider.'),
        };
    }
}
