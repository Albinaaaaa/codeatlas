<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class IndexRun extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'status',
        'trigger',
        'started_at',
        'completed_at',
        'failure_reason',
        'statistics',
    ];

    public function failPendingStage(string $stage, string $reason, bool $pendingOnly = true): void
    {
        DB::transaction(function () use ($stage, $reason, $pendingOnly) {
            if ($this->steps()->where('name', $stage)->whereIn('status', $pendingOnly ? ['pending'] : ['pending', 'running'])
                ->update(['status' => 'failed', 'completed_at' => now(), 'failure_reason' => $reason]) === 1) {
                self::query()->whereKey($this->id)->whereIn('status', ['pending', 'running'])
                    ->update(['status' => 'failed', 'completed_at' => now(), 'failure_reason' => $reason]);
            }
        });
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ProjectRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(ProjectRevision::class, 'project_revision_id');
    }

    /** @return HasMany<IndexRunStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(IndexRunStep::class);
    }

    /** @return HasMany<AnalysisIssue, $this> */
    public function analysisIssues(): HasMany
    {
        return $this->hasMany(AnalysisIssue::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'statistics' => 'array',
        ];
    }
}
