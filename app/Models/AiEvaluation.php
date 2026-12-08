<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed>|null $payload
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $evaluated_at
 */
class AiEvaluation extends Model
{
    /** @var list<string> */
    protected $hidden = ['payload', 'thesis_experiment_attempt_id', 'claim_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'score' => 'integer', 'needs_human_review' => 'boolean',
            'judge_attempts' => 'integer', 'round_attempts' => 'integer', 'claimed_at' => 'immutable_datetime', 'evaluated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AiEvaluationRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AiEvaluationRun::class, 'ai_evaluation_run_id');
    }

    /** @return BelongsTo<ThesisExperimentAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ThesisExperimentAttempt::class, 'thesis_experiment_attempt_id');
    }

    /** @return HasMany<AiEvaluationReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(AiEvaluationReview::class);
    }
}
