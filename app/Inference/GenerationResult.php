<?php

namespace App\Inference;

final readonly class GenerationResult
{
    /**
     * @param  'complete'|'truncated'|'unknown'  $completion
     * @param  array<string,mixed>  $providerMetadata
     */
    public function __construct(
        public string $requestedModel,
        public ?string $returnedModel,
        #[\SensitiveParameter] public string $text,
        public string $completion,
        public ?string $stopReason,
        public ?int $inputTokens,
        public ?int $outputTokens,
        public ?int $totalTokens,
        public float $inferenceWallMs,
        public ?int $nativeDurationNs,
        public float $providerWallMs,
        public array $providerMetadata = [],
    ) {}
}
