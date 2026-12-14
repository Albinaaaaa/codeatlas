<?php

namespace App\Models;

use App\Enums\ProjectSourceType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'name',
        'slug',
        'description',
    ];

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasOne<ProjectProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(ProjectProfile::class);
    }

    /** @return HasOne<ProjectSetting, $this> */
    public function settings(): HasOne
    {
        return $this->hasOne(ProjectSetting::class);
    }

    /** @return HasMany<ProjectTechnology, $this> */
    public function technologies(): HasMany
    {
        return $this->hasMany(ProjectTechnology::class);
    }

    /** @return HasMany<ProjectSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(ProjectSource::class);
    }

    /** @return HasMany<ProjectSource, $this> */
    public function connectedSources(): HasMany
    {
        return $this->sources()->where(fn ($query) => $query
            ->whereHas('local')->orWhereHas('activeUpload')
            ->orWhere(fn ($source) => $source->where('type', ProjectSourceType::GitHubRepository->value)->where('metadata->active', true)));
    }

    public function githubSource(): ?ProjectSource
    {
        return $this->sources()->where('type', ProjectSourceType::GitHubRepository->value)->where('metadata->active', true)->first();
    }

    public function pinnedRevisionId(): ?int
    {
        $github = $this->githubSource();
        if ($github !== null) {
            return $github->getAttribute('metadata')['revision_id'] ?? null;
        }

        return $this->activeUpload()?->project_revision_id;
    }

    public function activeUpload(): ?RepositoryUpload
    {
        return RepositoryUpload::query()->where('project_id', $this->id)->where('active', true)->first();
    }

    public function activeIndexRun(): ?IndexRun
    {
        $github = $this->githubSource();
        if ($github !== null) {
            $metadata = $github->getAttribute('metadata');

            return $this->indexRuns()->where('project_revision_id', $metadata['revision_id'])
                ->whereHas('revision', fn ($query) => $query->where('project_source_id', $github->id))
                ->find($metadata['run_id']);
        }

        $upload = $this->activeUpload();
        if ($upload !== null) {
            return $this->indexRuns()->where('project_revision_id', $upload->project_revision_id)
                ->whereHas('revision', fn ($query) => $query->where('project_source_id', $upload->project_source_id))
                ->find($upload->index_run_id);
        }

        $local = $this->connectedSources()->where('type', ProjectSourceType::LocalDirectory->value)->with('local')->first();
        if ($local === null || ! config('codeatlas.local_source_enabled')) {
            return null;
        }

        $run = $this->indexRuns()->whereHas('revision', fn ($query) => $query->where('project_source_id', $local->id))
            ->with('revision')->latest('id')->first();

        return $run?->revision->getAttribute('metadata')['source_directory'] === $local->local?->path ? $run : null;
    }

    /** @return HasMany<ProjectRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(ProjectRevision::class);
    }

    /** @return HasMany<IndexRun, $this> */
    public function indexRuns(): HasMany
    {
        return $this->hasMany(IndexRun::class);
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<RepositoryQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(RepositoryQuestion::class);
    }
}
