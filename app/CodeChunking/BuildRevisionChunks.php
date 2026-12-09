<?php

namespace App\CodeChunking;

use App\Models\CodeChunk;
use App\Models\CodeFile;
use App\Models\CodeSymbol;
use App\Models\ProjectRevision;
use App\PhpAnalysis\PhpFileInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class BuildRevisionChunks
{
    public function __construct(private readonly PhpCodeChunker $chunker) {}

    /** @return array{files: int, chunks: int, created: int, updated: int} */
    public function handle(int $revisionId): array
    {
        $result = $this->prepare($revisionId, false);
        unset($result['reused']);

        return $result;
    }

    /** @return array{files: int, chunks: int, created: int, updated: int, reused: bool} */
    public function ensurePrepared(int $revisionId): array
    {
        return $this->prepare($revisionId, true);
    }

    /** @return array{files: int, chunks: int, created: int, updated: int, reused: bool} */
    private function prepare(int $revisionId, bool $reuse): array
    {
        return DB::transaction(function () use ($revisionId, $reuse): array {
            // Read readiness only after taking the same cross-process lock as explicit rebuilds.
            $revision = ProjectRevision::query()->lockForUpdate()->find($revisionId);
            if ($revision === null) {
                throw new RuntimeException('Project revision does not exist.');
            }
            $files = CodeFile::query()->where('project_id', $revision->project_id)
                ->where('project_revision_id', $revision->id)->where('language', 'PHP');
            $run = $revision->indexRuns()->where('project_id', $revision->project_id)->latest('id')->first();
            $statistics = $run?->getAttribute('statistics');
            if ($run === null || $run->status !== 'completed'
                || ! is_array($statistics) || ($statistics['php_files_analyzed'] ?? null) !== $files->count()) {
                throw new RuntimeException('Revision requires a completed PHP index before building chunks.');
            }
            $metadata = $revision->getAttribute('metadata');
            $snapshot = is_array($metadata) ? ($metadata['snapshot'] ?? []) : [];
            $expected = 'projects/'.$revision->project_id.'/revisions/'.$revision->id;
            if (! is_array($snapshot) || ($snapshot['disk'] ?? null) !== 'repository_snapshots'
                || ($snapshot['path'] ?? null) !== $expected) {
                throw new RuntimeException('Revision has no usable private snapshot.');
            }
            $disk = Storage::disk('repository_snapshots');
            $root = $this->inside($disk->path(''), $expected);
            if (! is_dir($root)) {
                throw new RuntimeException('Revision snapshot is unavailable.');
            }
            $manifest = $files->orderBy('id')->get(['id', 'path', 'content_hash', 'line_count']);
            $identity = hash('sha256', json_encode([
                1, $revision->project_id, $revision->id, $revision->project_source_id, $revision->identifier,
                $snapshot, PhpCodeChunker::VERSION, $manifest->toArray(),
            ], JSON_THROW_ON_ERROR));
            $preparation = $metadata['chunk_preparation'] ?? null;
            $stored = $reuse && is_array($preparation) && ($preparation['identity'] ?? null) === $identity
                && ($preparation['algorithm_version'] ?? null) === PhpCodeChunker::VERSION
                ? $this->chunkManifest($revision) : null;
            $ready = $stored !== null && $stored === ($preparation['manifest'] ?? null);
            $result = ['files' => 0, 'chunks' => $ready ? $stored['chunks'] : 0, 'created' => 0, 'updated' => 0, 'reused' => $ready];
            foreach ($manifest as $file) {
                $path = $this->inside($root, $file->path);
                $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
                if ($content === false || ! hash_equals($file->content_hash, hash('sha256', $content))) {
                    throw new RuntimeException('Snapshot file is unreadable or differs from its indexed hash: '.$file->path);
                }
                $result['files']++;
                if ($ready) {
                    continue;
                }
                $symbols = CodeSymbol::query()->where('project_id', $revision->project_id)
                    ->where('project_revision_id', $revision->id)->where('code_file_id', $file->id)->get();
                $chunks = $this->chunker->chunks(new PhpFileInput((int) $file->id, $file->path, $content), $symbols);
                $scope = ['project_id' => $revision->project_id, 'project_revision_id' => $revision->id, 'code_file_id' => $file->id];
                foreach ($chunks as $index => $attributes) {
                    $chunk = CodeChunk::query()->where([...$scope, 'chunk_index' => $index])->first() ?? new CodeChunk;
                    $new = ! $chunk->exists;
                    // PostgreSQL jsonb reorders object keys; equivalent metadata must remain unchanged.
                    if (! $new && $chunk->metadata == $attributes['metadata']) {
                        unset($attributes['metadata']);
                    }
                    $chunk->forceFill([...$scope, 'chunk_index' => $index, ...$attributes]);
                    if ($chunk->isDirty()) {
                        $chunk->save();
                        $result[$new ? 'created' : 'updated']++;
                    }
                }
                CodeChunk::query()->where($scope)->where(fn ($query) => $query
                    ->where('chunk_index', '<', 0)->orWhere('chunk_index', '>=', count($chunks)))->delete();
                $result['chunks'] += count($chunks);
            }
            if (! $ready) {
                CodeChunk::query()->where('project_id', $revision->project_id)->where('project_revision_id', $revision->id)
                    ->whereNotIn('code_file_id', $manifest->modelKeys())->delete();
                // The marker and all reconciled rows become visible together, including an empty preparation.
                $revision->forceFill(['metadata' => [
                    ...$metadata,
                    'chunk_preparation' => ['identity' => $identity, 'algorithm_version' => PhpCodeChunker::VERSION,
                        'manifest' => $this->chunkManifest($revision)],
                ]])->save();
            }

            return $result;
        });
    }

    /** @return array{chunks: int, sha256: string} */
    private function chunkManifest(ProjectRevision $revision): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach (CodeChunk::query()->where('project_id', $revision->project_id)->where('project_revision_id', $revision->id)
            ->orderBy('code_file_id')->orderBy('chunk_index')->cursor() as $chunk) {
            $metadata = $chunk->getAttribute('metadata');
            if (is_array($metadata)) {
                ksort($metadata);
            }
            hash_update($hash, json_encode([
                $chunk->id, $chunk->code_file_id, $chunk->code_symbol_id, $chunk->chunk_index,
                $chunk->start_line, $chunk->end_line, hash('sha256', $chunk->content), $metadata,
            ], JSON_THROW_ON_ERROR)."\n");
            $count++;
        }

        return ['chunks' => $count, 'sha256' => hash_final($hash)];
    }

    private function inside(string $root, string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
            || str_contains($relative, ':') || str_starts_with($relative, '/')
            || array_intersect(explode('/', $relative), ['', '.', '..']) !== []) {
            throw new RuntimeException('Invalid snapshot-relative path.');
        }
        $root = realpath($root);
        $candidate = $root;
        foreach (explode('/', $relative) as $segment) {
            $candidate .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($candidate)) {
                throw new RuntimeException('Snapshot paths must not contain symbolic links.');
            }
        }
        $path = $root === false ? false : realpath($root.DIRECTORY_SEPARATOR.$relative);
        $prefix = $root.DIRECTORY_SEPARATOR;
        if ($path === false || ! str_starts_with(
            PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path,
            PHP_OS_FAMILY === 'Windows' ? strtolower($prefix) : $prefix,
        )) {
            throw new RuntimeException('Snapshot path is missing or outside its private root.');
        }

        return $path;
    }
}
