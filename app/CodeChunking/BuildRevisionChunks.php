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
    public function __construct(private readonly PhpCodeChunker $chunker, private readonly ProductSourceChunker $product) {}

    /** @return array{files: int, chunks: int, created: int, updated: int} */
    public function handle(int $revisionId): array
    {
        $result = $this->prepare($revisionId, false);
        unset($result['reused']);

        return $result;
    }

    /** @return array{files: int, chunks: int, created: int, updated: int, reused: bool} */
    public function ensurePrepared(int $revisionId, ChunkingProfile $profile = ChunkingProfile::PhpLines): array
    {
        return $this->prepare($revisionId, true, $profile);
    }

    /** @return array{files: int, chunks: int, created: int, updated: int, reused: bool} */
    private function prepare(int $revisionId, bool $reuse, ChunkingProfile $profile = ChunkingProfile::PhpLines): array
    {
        return DB::transaction(function () use ($revisionId, $reuse, $profile): array {
            // Read readiness only after taking the same cross-process lock as explicit rebuilds.
            $revision = ProjectRevision::query()->lockForUpdate()->find($revisionId);
            if ($revision === null) {
                throw new RuntimeException('Project revision does not exist.');
            }
            $files = CodeFile::query()->where('project_id', $revision->project_id)->where('project_revision_id', $revision->id);
            $php = (clone $files)->where('language', 'PHP');
            $run = $revision->indexRuns()->where('project_id', $revision->project_id)->latest('id')->first();
            $statistics = $run?->getAttribute('statistics');
            if ($run === null || $run->status !== 'completed'
                || ! is_array($statistics) || ($statistics['php_files_analyzed'] ?? null) !== $php->count()) {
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
            $legacy = $profile === ChunkingProfile::PhpLines;
            $marker = $legacy ? 'chunk_preparation' : 'product_chunk_preparation';
            $manifest = $legacy ? $php->orderBy('id')->get(['id', 'path', 'content_hash', 'line_count'])
                : $files->whereIn('language', $this->product->languages())
                    ->where('size_bytes', '<=', ProductSourceChunker::MAX_FILE_BYTES)
                    ->orderBy('id')->get(['id', 'path', 'content_hash', 'line_count', 'language', 'size_bytes'])
                    ->filter($this->product->includes(...))->values();
            $profileScope = ['project_id' => $revision->project_id, 'project_revision_id' => $revision->id,
                'chunking_profile' => $profile->value];
            $identity = hash('sha256', json_encode([
                1, $revision->project_id, $revision->id, $revision->project_source_id, $revision->identifier,
                $snapshot, $profile->value, $manifest->toArray(),
            ], JSON_THROW_ON_ERROR));
            $preparation = $metadata[$marker] ?? null;
            $stored = $reuse && is_array($preparation) && ($preparation['identity'] ?? null) === $identity
                && ($preparation['algorithm_version'] ?? null) === $profile->value
                ? $this->chunkManifest($profileScope) : null;
            $ready = $stored !== null && $stored === ($preparation['manifest'] ?? null);
            $result = ['files' => 0, 'chunks' => $ready ? $stored['chunks'] : 0, 'created' => 0, 'updated' => 0, 'reused' => $ready];
            foreach ($manifest as $file) {
                $path = $this->inside($root, $file->path);
                $content = is_file($path) && is_readable($path)
                    ? file_get_contents($path, length: $legacy ? null : ProductSourceChunker::MAX_FILE_BYTES + 1) : false;
                if ($content === false || ! hash_equals($file->content_hash, hash('sha256', $content))) {
                    throw new RuntimeException('Snapshot file is unreadable or differs from its indexed hash: '.$file->path);
                }
                if (! $legacy && strlen($content) > ProductSourceChunker::MAX_FILE_BYTES) {
                    throw new RuntimeException('Snapshot file exceeds the product chunking limit: '.$file->path);
                }
                $result['files']++;
                if ($ready) {
                    continue;
                }
                $symbols = $legacy || $file->language === 'PHP' ? CodeSymbol::query()->where('project_id', $revision->project_id)
                    ->where('project_revision_id', $revision->id)->where('code_file_id', $file->id)->get() : [];
                $input = new PhpFileInput((int) $file->id, $file->path, $content);
                $chunks = $legacy ? $this->chunker->chunks($input, $symbols)
                    : $this->product->chunks($input, (string) $file->language, $file->content_hash, $symbols);
                $scope = [...$profileScope, 'code_file_id' => $file->id];
                $count = 0;
                foreach ($chunks as $index => $attributes) {
                    $count++;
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
                    ->where('chunk_index', '<', 0)->orWhere('chunk_index', '>=', $count))->delete();
                $result['chunks'] += $count;
            }
            if (! $ready) {
                CodeChunk::query()->where($profileScope)->whereNotIn('code_file_id', $manifest->modelKeys())->delete();
                // The marker and all reconciled rows become visible together, including an empty preparation.
                $revision->forceFill(['metadata' => [
                    ...$metadata,
                    $marker => ['identity' => $identity, 'algorithm_version' => $profile->value,
                        'manifest' => $this->chunkManifest($profileScope)],
                ]])->save();
            }

            return $result;
        });
    }

    /**
     * @param  array{project_id:int,project_revision_id:int,chunking_profile:string}  $scope
     * @return array{chunks: int, sha256: string}
     */
    private function chunkManifest(array $scope): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach (CodeChunk::query()->where($scope)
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
