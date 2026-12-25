<?php

namespace App\Jobs;

use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\Inference\GenerationException;
use App\Models\ProjectRevision;
use App\Models\RepositoryQuestion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class AnswerRepositoryQuestionJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 20;

    public int $timeout = 720;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 720;

    public function __construct(public readonly int $questionId)
    {
        $this->onConnection('redis')->onQueue('ask');
    }

    public function uniqueId(): string
    {
        return (string) $this->questionId;
    }

    public function handle(BuildRevisionChunks $chunks, GenerateRepositoryAnswer $inference): void
    {
        $claimed = DB::transaction(function (): bool {
            $question = RepositoryQuestion::query()->lockForUpdate()->findOrFail($this->questionId);
            if ($question->status !== 'queued') {
                return false;
            }
            $question->forceFill(['status' => 'preparing', 'started_at' => now(), 'heartbeat_at' => now(), 'safe_error' => null])->save();

            return true;
        });
        if (! $claimed) {
            return;
        }

        $question = RepositoryQuestion::query()->findOrFail($this->questionId);
        try {
            $revision = ProjectRevision::query()->where('project_id', $question->project_id)->findOrFail($question->project_revision_id);
            $metadata = $revision->getAttribute('metadata');
            $snapshot = is_array($metadata) ? ($metadata['snapshot'] ?? null) : null;
            $fingerprint = is_array($snapshot) ? ($snapshot['fingerprint'] ?? null) : null;
            if (! is_string($fingerprint) || ! hash_equals($question->revision_fingerprint, $fingerprint)
                || $revision->identifier !== 'snapshot:sha256:'.$fingerprint
                || ($snapshot['disk'] ?? null) !== 'repository_snapshots') {
                throw new \RuntimeException('Revision snapshot identity is unavailable.');
            }

            // This service reads and verifies the immutable snapshot; it never scans the live project source.
            $chunks->ensurePrepared($revision->id, $question->chunkingProfile());
            $question->forceFill(['status' => 'running', 'heartbeat_at' => now()])->save();
            $attempt = $inference->handle($question);
            $context = $attempt['context'];

            $selected = $this->safeChunks($context['selected_chunks']);
            $assessment = $attempt['evidence'] ?? null;
            $withheld = $assessment !== null && $assessment['status'] !== 'sufficient';
            $evidence = [
                'source_context' => $this->safeContext($context['selected_context'], $selected),
                'source_chunks' => $selected,
                'retrieval_evidence' => $assessment,
                'prompt_sha256' => $withheld ? null : $context['prompt_hash'],
                'estimated_prompt_tokens' => $withheld ? null : $context['token_usage']['prompt_tokens'],
            ];
            if ($withheld) {
                $question->forceFill($evidence + ['status' => 'completed', 'heartbeat_at' => now(), 'completed_at' => now()])->save();

                return;
            }
            $failure = $attempt['error'];
            if ($failure !== null) {
                $status = $failure->submissionAttempted ? 'incomplete' : 'failed';
                $question->forceFill($evidence + [
                    'status' => $status,
                    'completion_status' => $status,
                    'safe_error' => $failure->userMessage,
                    'error_code' => $failure->kind,
                    ...($question->requested_provider === 'groq' ? ['inference_wall_ms' => $failure->inferenceWallMs] : []),
                    'heartbeat_at' => now(),
                    'completed_at' => now(),
                ])->save();

                return;
            }
            $result = $attempt['result'];
            assert($result !== null);
            $status = $result->completion === 'complete' ? 'completed' : 'incomplete';
            $error = $status === 'completed' || $question->requested_provider !== 'groq' ? null : match (true) {
                $result->text === '' => 'empty_answer',
                $result->completion === 'truncated' => 'truncated',
                default => 'unknown_completion',
            };
            $question->forceFill($evidence + [
                'answer' => $result->text === '' && $question->requested_provider === 'groq' ? null : $result->text,
                'returned_model' => $result->returnedModel,
                'actual_input_tokens' => $result->inputTokens,
                'actual_output_tokens' => $result->outputTokens,
                'actual_total_tokens' => $result->totalTokens,
                'inference_duration_ns' => $result->nativeDurationNs,
                'inference_wall_ms' => $result->inferenceWallMs,
                'completion_status' => $result->completion,
                'stop_reason' => $result->stopReason,
                'status' => $status,
                'error_code' => $error,
                'safe_error' => $status === 'completed' ? null : 'The model stopped before completing its answer.',
                'heartbeat_at' => now(),
                'completed_at' => now(),
            ])->save();
        } catch (GenerationException $failure) {
            $question->forceFill(['status' => 'failed', 'completion_status' => 'failed', 'error_code' => $failure->kind,
                'safe_error' => $failure->userMessage, 'heartbeat_at' => now(), 'completed_at' => now()])->save();
        } catch (LockTimeoutException) {
            $question->forceFill(['status' => 'queued', 'started_at' => null, 'heartbeat_at' => now()])->save();
            if ($this->attempts() < 8) {
                $this->release(30);

                return;
            }
            $question->forceFill(['status' => 'incomplete', 'safe_error' => 'Another inference is still running. Submit the question again later.',
                'completed_at' => now()])->save();
        } catch (Throwable) {
            $question->forceFill(['status' => 'failed', 'safe_error' => 'The repository snapshot or inference service could not complete this question.',
                'heartbeat_at' => now(), 'completed_at' => now()])->save();
        }
    }

    public function failed(?Throwable $exception): void
    {
        RepositoryQuestion::query()->whereKey($this->questionId)->whereIn('status', ['queued', 'preparing', 'running'])
            ->update(['status' => 'incomplete', 'safe_error' => 'The background worker stopped before the answer was saved.',
                'completed_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function safeChunks(mixed $chunks): array
    {
        if (! is_array($chunks)) {
            return [];
        }

        $safe = [];
        foreach ($chunks as $chunk) {
            if (! is_array($chunk) || ! is_string($chunk['path'] ?? null)
                || preg_match('/\A(?:[A-Za-z]:|[\/\\\\])/', $chunk['path']) === 1
                || str_contains($chunk['path'], "\0")
                || array_intersect(explode('/', $chunk['path']), ['', '.', '..']) !== []
                || ! is_int($chunk['start_line'] ?? null) || ! is_int($chunk['end_line'] ?? null)
                || $chunk['start_line'] < 1 || $chunk['end_line'] < $chunk['start_line']) {
                continue;
            }
            $safe[] = array_intersect_key($chunk, array_flip([
                'chunk_id', 'revision_id', 'revision_identifier', 'path', 'start_line', 'end_line', 'rank', 'score',
                'reason', 'selection_reason', 'content_hash',
            ]));
        }

        return $safe;
    }

    /**
     * @param  list<array<string, mixed>>  $chunks
     * @return list<array{source: string, content: string}>
     */
    private function safeContext(mixed $context, array $chunks): array
    {
        if (! is_array($context)) {
            return [];
        }
        $allowed = [];
        foreach ($chunks as $chunk) {
            $allowed[$chunk['path'].':'.$chunk['start_line'].'-'.$chunk['end_line']] = true;
        }
        $sources = [];
        foreach ($context as $source) {
            if (is_array($source) && is_string($source['source'] ?? null) && isset($allowed[$source['source']])
                && is_string($source['content'] ?? null)) {
                $sources[] = ['source' => $source['source'], 'content' => $source['content']];
            }
        }

        return $sources;
    }
}
