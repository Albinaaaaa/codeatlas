<?php

namespace App\Inference;

use InvalidArgumentException;

final readonly class GenerationRequest
{
    /** @param array<string,int|float> $options */
    public function __construct(
        public string $model,
        #[\SensitiveParameter] public string $prompt,
        public int $maxOutputTokens,
        public ?int $contextWindowTokens,
        public array $options,
        public int $timeoutSeconds,
        public int $connectTimeoutSeconds,
        public ?int $lockWaitSeconds = null,
    ) {
        if (trim($model) === '' || trim($prompt) === '' || $maxOutputTokens < 1
            || $timeoutSeconds < 1 || $connectTimeoutSeconds < 1
            || ($contextWindowTokens !== null && $contextWindowTokens < $maxOutputTokens)
            || ($lockWaitSeconds !== null && $lockWaitSeconds < 1)) {
            throw new InvalidArgumentException('Invalid generation request.');
        }
    }
}
