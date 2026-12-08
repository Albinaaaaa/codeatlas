<?php

namespace App\Research;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class AiJudgeException extends RuntimeException implements ShouldntReport
{
    /** @param array<string, mixed> $observation */
    public function __construct(string $message, public readonly bool $retryable = false,
        #[\SensitiveParameter] public readonly array $observation = [])
    {
        parent::__construct($message);
    }
}
