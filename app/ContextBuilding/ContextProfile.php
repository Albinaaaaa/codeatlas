<?php

namespace App\ContextBuilding;

use InvalidArgumentException;

final readonly class ContextProfile
{
    public function __construct(
        public int $sourceBudget,
        public int $contextWindow,
        public int $maxOutputTokens,
        public int $safetyMarginPercent,
        public int $templateAllowance,
        public string $template,
        public string $promptVersion,
        public string $protocolVersion,
        public string $estimator = ConservativeTokenEstimator::METHOD,
    ) {
        if (min($sourceBudget, $contextWindow, $maxOutputTokens, $safetyMarginPercent, $templateAllowance) < 1
            || $safetyMarginPercent > 100 || $estimator !== ConservativeTokenEstimator::METHOD) {
            throw new InvalidArgumentException('Invalid context limits, token estimator or safety margin.');
        }
        if (! mb_check_encoding($template, 'UTF-8') || substr_count($template, '{{context}}') !== 1
            || substr_count($template, '{{question}}') !== 1 || $promptVersion === '' || $protocolVersion === '') {
            throw new InvalidArgumentException('A versioned prompt template with exactly one context and question placeholder is required.');
        }
    }

    /**
     * Compatibility default for both thesis and the initial product models.
     * Only prompt and budget settings are shared, never the thesis model allowlist.
     */
    public static function fromThesis(): self
    {
        $integer = static function (string $key): int {
            $value = config($key);
            if (! is_int($value) || $value < 1) {
                throw new InvalidArgumentException($key.' must be a positive integer.');
            }

            return $value;
        };
        $string = static function (string $key): string {
            $value = config($key);
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException($key.' must be a non-empty string.');
            }

            return $value;
        };

        return new self($integer('thesis.context_token_budget'), $integer('thesis.context_window_tokens'),
            $integer('thesis.max_output_tokens'), $integer('thesis.token_estimation.safety_margin_percent'),
            $integer('thesis.token_estimation.chat_template_allowance_tokens'), $string('thesis.prompt.template'),
            $string('thesis.prompt.version'), $string('thesis.protocol_version'), $string('thesis.token_estimation.method'));
    }
}
