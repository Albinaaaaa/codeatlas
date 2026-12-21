<?php

namespace App\Inference;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class GenerationException extends RuntimeException implements ShouldntReport
{
    /** @param array<string,mixed> $providerMetadata */
    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly bool $submissionAttempted,
        public readonly ?float $inferenceWallMs,
        public readonly float $providerWallMs,
        public readonly string $userMessage,
        #[\SensitiveParameter] public readonly array $providerMetadata = [],
    ) {
        parent::__construct($message);
    }
}
