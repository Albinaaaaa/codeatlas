<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProjectRevision extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'identifier',
        'branch',
        'commit_hash',
        'message',
        'author_name',
        'author_email',
        'committed_at',
        'metadata',
    ];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ProjectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ProjectSource::class, 'project_source_id');
    }

    /** @return HasMany<IndexRun, $this> */
    public function indexRuns(): HasMany
    {
        return $this->hasMany(IndexRun::class);
    }

    /** @return HasOne<IndexRun, $this> */
    public function latestIndexRun(): HasOne
    {
        return $this->hasOne(IndexRun::class)->latestOfMany();
    }

    /** @return HasOne<IndexRun, $this> */
    public function lastSuccessfulIndexRun(): HasOne
    {
        return $this->hasOne(IndexRun::class)->ofMany(['completed_at' => 'max', 'id' => 'max'], fn ($query) => $query->where('status', 'completed'));
    }

    /** @return HasMany<RepositoryQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(RepositoryQuestion::class);
    }

    public function snapshotFingerprint(): ?string
    {
        $snapshot = $this->getAttribute('metadata')['snapshot'] ?? null;
        $fingerprint = $snapshot['fingerprint'] ?? null;

        return is_string($fingerprint) && preg_match('/\A[a-f0-9]{64}\z/', $fingerprint)
            && $this->identifier === 'snapshot:sha256:'.$fingerprint
            && ($snapshot['disk'] ?? null) === 'repository_snapshots'
            && ($snapshot['path'] ?? null) === 'projects/'.$this->project_id.'/revisions/'.$this->id
            ? $fingerprint
            : null;
    }

    /** @return HasMany<CodeFile, $this> */
    public function codeFiles(): HasMany
    {
        return $this->hasMany(CodeFile::class);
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
            'committed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
