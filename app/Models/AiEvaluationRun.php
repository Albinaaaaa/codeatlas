<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed> $configuration
 * @property array<string, mixed>|null $provider_identity
 * @property array<string, mixed>|null $sample
 */
class AiEvaluationRun extends Model
{
    /** @var list<string> */
    protected $hidden = ['configuration', 'execution_identity'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['configuration' => 'encrypted:array', 'provider_identity' => 'array', 'sample' => 'array',
            'external_opt_in_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<ResearchExperiment, $this> */
    public function experiment(): BelongsTo
    {
        return $this->belongsTo(ResearchExperiment::class, 'research_experiment_id');
    }

    /** @return HasMany<AiEvaluation, $this> */
    public function evaluations(): HasMany
    {
        return $this->hasMany(AiEvaluation::class);
    }
}
