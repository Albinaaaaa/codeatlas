<?php

namespace App\Inference;

use InvalidArgumentException;

final readonly class GenerationProviderResolver
{
    public function __construct(private OllamaGenerationProvider $ollama, private GroqGenerationProvider $groq) {}

    public function resolve(string $providerId): GenerationProvider
    {
        return match ($providerId) {
            'ollama' => $this->ollama,
            'groq' => $this->groq,
            default => throw new InvalidArgumentException('Unsupported generation provider.'),
        };
    }
}
