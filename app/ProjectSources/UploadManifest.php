<?php

namespace App\ProjectSources;

use App\Models\Project;
use App\RepositoryScanning\RepositoryFilePolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class UploadManifest
{
    public const MAX_FILES = 512;

    public const FILE_BYTES = 524288;

    public const TOTAL_BYTES = 16777216;

    public const BATCH_FILES = 8;

    public const BATCH_BYTES = 786432;

    /** @return array<string,int> */
    public static function limits(Project $project): array
    {
        return [
            'files' => min(self::MAX_FILES, max(1, (int) config('codeatlas.repository_scan.max_files'))),
            'bytes' => min(self::TOTAL_BYTES, max(1, (int) config('codeatlas.repository_scan.max_total_size'))),
            'fileBytes' => min(self::FILE_BYTES, max(1, (int) ($project->settings()->value('max_file_size') ?? config('codeatlas.repository_scan.max_file_size')))),
            'entries' => max(1, (int) config('codeatlas.repository_scan.max_entries')),
            'batchFiles' => self::BATCH_FILES, 'batchBytes' => self::BATCH_BYTES,
        ];
    }

    public function __construct(private readonly RepositoryFilePolicy $policy) {}

    /**
     * @param  array<mixed>  $manifest
     * @return list<array{path:string,size:int,sha256:string}>
     */
    public function validate(array $manifest): array
    {
        Validator::make(['manifest' => $manifest], [
            'manifest' => ['required', 'array', 'list', 'max:'.self::MAX_FILES],
            'manifest.*' => ['required', 'array:path,size,sha256'],
            'manifest.*.path' => ['required', 'string', 'max:240'],
            'manifest.*.size' => ['required', 'integer', 'min:0', 'max:'.self::FILE_BYTES],
            'manifest.*.sha256' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        $destinations = [];
        foreach ($manifest as $index => $file) {
            $path = $file['path'];
            $manifest[$index] = ['path' => $path, 'size' => (int) $file['size'], 'sha256' => $file['sha256']];
            $error = fn () => ValidationException::withMessages(["manifest.$index.path" => 'Excluded, ambiguous or invalid repository path.']);
            if ($this->policy->excludesFile($path)) {
                throw $error();
            }
            self::registerPath($path, false, $destinations, "manifest.$index.path");
        }
        if (array_sum(array_column($manifest, 'size')) > self::TOTAL_BYTES) {
            throw ValidationException::withMessages(['manifest' => 'Session exceeds 16 MiB.']);
        }

        return $manifest;
    }

    /** @param array<string|int,string|false> $destinations */
    public static function registerPath(string $path, bool $isDirectory, array &$destinations, string $field = 'path'): void
    {
        $error = fn () => ValidationException::withMessages([$field => 'Excluded, ambiguous or invalid repository path.']);
        $prefix = '';
        foreach (explode('/', $path) as $segment) {
            if (! preg_match('/\A[A-Za-z0-9._@+() -]+\z/', $segment)
                || trim($segment) !== $segment || str_ends_with($segment, '.')
                || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/i', $segment)) {
                throw $error();
            }
            $prefix = $prefix === '' ? $segment : $prefix.'/'.$segment;
            $key = strtolower($prefix);
            $directory = $isDirectory || $prefix !== $path;
            if (isset($destinations[$key]) && (! $directory || $destinations[$key] !== $prefix)) {
                throw $error();
            }
            $destinations[$key] = $directory ? $prefix : false;
        }
    }
}
