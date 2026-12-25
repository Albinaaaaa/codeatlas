<?php

namespace App\Models;

use App\CodeChunking\ChunkingProfile;
use App\CodeRetrieval\SmartRetrieval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property list<array{source: string, content: string}>|null $source_context
 * @property list<array<string, mixed>>|null $source_chunks
 * @property Carbon|null $consented_at
 * @property ChunkingProfile|null $chunking_profile
 * @property array<string, mixed>|null $retrieval_evidence
 */
class RepositoryQuestion extends Model
{
    protected $hidden = ['question', 'answer', 'source_context', 'source_chunks', 'retrieval_evidence'];

    /** @var list<string> */
    protected $fillable = [
        'public_id', 'user_id', 'project_id', 'project_revision_id', 'revision_fingerprint', 'question',
        'requested_model', 'retrieval_method', 'status', 'answer', 'source_context', 'source_chunks', 'prompt_sha256',
        'estimated_prompt_tokens', 'actual_input_tokens', 'actual_output_tokens', 'inference_duration_ns',
        'inference_wall_ms', 'completion_status', 'stop_reason', 'safe_error', 'idempotency_key', 'request_sha256',
        'queued_at', 'started_at', 'heartbeat_at', 'completed_at',
        'requested_provider', 'returned_model', 'model_profile_version', 'error_code',
        'consent_version', 'consented_at', 'actual_total_tokens', 'retrieval_version', 'chunking_profile',
    ];

    public static function configuredRetrievalVersion(string $method): int
    {
        if ($method === 'smart') {
            return SmartRetrieval::VERSION;
        }

        return $method === 'keyword' && config('codeatlas.ask.keyword_v2') === true ? 2 : 1;
    }

    public function retrievalVersion(): int
    {
        return $this->retrieval_version ?? 1;
    }

    public static function configuredChunkingProfile(): ChunkingProfile
    {
        return config('codeatlas.ask.product_chunking_v2') === true ? ChunkingProfile::ProductSource : ChunkingProfile::PhpLines;
    }

    public function chunkingProfile(): ChunkingProfile
    {
        return $this->chunking_profile ?? ChunkingProfile::PhpLines;
    }

    public function fingerprint(): string
    {
        return self::requestFingerprint($this->user_id, $this->project_id, $this->project_revision_id,
            $this->question, $this->requested_model, $this->retrieval_method, $this->requested_provider, $this->consent_version);
    }

    public static function requestFingerprint(int $userId, int $projectId, int $revisionId, #[\SensitiveParameter] string $question,
        string $model, string $method, ?string $provider, ?string $consentVersion): string
    {
        $data = ['revision_id' => $revisionId, 'question' => $question, 'model' => $model, 'retrieval_method' => $method];
        if ($provider !== null) {
            $data += ['provider' => $provider, 'user_id' => $userId, 'project_id' => $projectId, 'consent_version' => $consentVersion];
        }

        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'question' => 'encrypted',
            'answer' => 'encrypted',
            'source_context' => 'encrypted:array',
            'source_chunks' => 'encrypted:array',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'completed_at' => 'datetime',
            'consented_at' => 'datetime',
            'estimated_prompt_tokens' => 'integer',
            'actual_input_tokens' => 'integer',
            'actual_output_tokens' => 'integer',
            'actual_total_tokens' => 'integer',
            'retrieval_version' => 'integer',
            'chunking_profile' => ChunkingProfile::class,
            'retrieval_evidence' => 'encrypted:array',
            'inference_duration_ns' => 'integer',
            'inference_wall_ms' => 'decimal:3',
        ];
    }
}
