<?php

namespace App\GitHub;

use App\Models\Project;
use App\ProjectSources\UploadManifest;
use App\RepositoryScanning\RepositoryFilePolicy;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SensitiveParameter;
use ZipArchive;

final class GitHubArchive
{
    public function __construct(private Filesystem $files, private RepositoryFilePolicy $policy) {}

    public static function remaining(float $deadline): int
    {
        $seconds = (int) ($deadline - microtime(true));
        if ($seconds < 1) {
            throw new RuntimeException('Import timed out.', 504);
        }

        return $seconds;
    }

    public function prune(): void
    {
        $root = Storage::disk('repository_uploads')->path('');
        if (! is_dir($root)) {
            return;
        }
        foreach (new \DirectoryIterator($root) as $item) {
            if (preg_match('/^github-[a-f0-9]{32}$/D', $item->getFilename()) && ! $item->isLink() && $item->isDir() && $item->getMTime() < time() - 3600) {
                $this->files->deleteDirectory($item->getPathname());
            }
        }
    }

    public function stage(Project $project, #[SensitiveParameter] string $token, string $repository, string $sha, float $deadline, Closure $publish): void
    {
        $dir = Storage::disk('repository_uploads')->path('github-'.bin2hex(random_bytes(16)));
        $this->files->makeDirectory($dir, 0700, true);
        try {
            $bytes = $this->download($token, $repository, $sha, $dir.'/source.zip', $deadline);
            $this->files->makeDirectory($dir.'/tree', 0700);
            [$manifest, $excluded] = $this->unpack($project, $dir, $bytes, $deadline, $sha);
            $publish($dir.'/tree', $manifest, $excluded);
        } finally {
            $this->files->deleteDirectory($dir);
        }
    }

    private function download(#[SensitiveParameter] string $token, string $repository, string $sha, string $file, float $deadline): int
    {
        $client = static function () use ($deadline) {
            $timeout = min(15, self::remaining($deadline));

            return Http::withoutRedirecting()->withUserAgent('CodeAtlas')->connectTimeout(min(3, $timeout))->timeout($timeout)
                ->withOptions(['stream' => true, 'read_timeout' => min(4, $timeout), 'decode_content' => false]);
        };
        $response = $client()->withToken($token)->accept('application/vnd.github+json')->withHeader('X-GitHub-Api-Version', '2026-03-10')
            ->get("https://api.github.com/repos/{$repository}/zipball/{$sha}");
        $response->toPsrResponse()->getBody()->close();
        if ($response->status() !== 302) {
            throw new RuntimeException('Archive unavailable.', $response->status());
        }
        $url = $response->header('Location');
        $path = preg_quote($repository, '~');
        if (! preg_match('~\Ahttps://codeload\.github\.com/'.$path.'/(?:legacy\.zip|zip)/'.$sha.'(?:\?[A-Za-z0-9%._&=+/-]+)?\z~i', $url)) {
            throw new RuntimeException('Unexpected archive location.');
        }

        $deadline = min($deadline, microtime(true) + 15);
        $download = $client()->get($url);
        $body = $download->toPsrResponse()->getBody();
        try {
            if (! $download->ok()) {
                throw new RuntimeException('Archive unavailable.', $download->status());
            }
            $limit = min(config('codeatlas.github_import.archive_bytes'), config('codeatlas.github_import.temporary_bytes'));
            $written = 0;
            $out = fopen($file, 'xb');
            if (! $out) {
                throw new RuntimeException('Cannot stage archive.');
            }
            try {
                while (true) {
                    self::remaining($deadline);
                    $part = $body->read(65536);
                    if ($part === '' && $body->eof()) {
                        break;
                    }
                    $written += strlen($part);
                    if ($written > $limit) {
                        throw new RuntimeException('Archive limit exceeded.', 413);
                    }
                    if ($part === '' || fwrite($out, $part) !== strlen($part)) {
                        throw new RuntimeException('Archive interrupted.');
                    }
                }
            } finally {
                fclose($out);
            }
            if ($download->header('Content-Length') !== '' && (int) $download->header('Content-Length') !== $written) {
                throw new RuntimeException('Incomplete archive.');
            }

            return $written;
        } finally {
            $body->close();
        }
    }

    /** @return array{list<array{path:string,hash:string,size:int}>,int} */
    private function unpack(Project $project, string $dir, int $bytes, float $deadline, string $sha): array
    {
        // Reject oversized central directories before libzip allocates entry objects.
        // GitHub emits a single-volume ZIP with either no comment or the commit SHA.
        $tail = file_get_contents($dir.'/source.zip', false, null, max(0, $bytes - 62));
        $end = is_string($tail) ? strrpos($tail, "PK\x05\x06") : false;
        if ($end === false || strlen($tail) - $end < 22) {
            throw new RuntimeException('Invalid ZIP trailer.', 422);
        }
        $header = unpack('vdisk/vstart/vlocal/vcount/Vsize/Voffset/vcomment', substr($tail, $end + 4));
        if (! $header || $header['disk'] || $header['start'] || $header['local'] !== $header['count']
            || $bytes !== $header['offset'] + $header['size'] + 22 + $header['comment']) {
            throw new RuntimeException('Invalid ZIP directory.', 422);
        }
        $limits = UploadManifest::limits($project);
        $archive = config('codeatlas.github_import');
        if ($header['count'] > min($limits['entries'], $archive['entries'])) {
            throw new RuntimeException('Entry limit exceeded.', 413);
        }
        $zip = new ZipArchive;
        if ($zip->open($dir.'/source.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid archive.', 422);
        }
        try {
            if ($zip->numFiles !== $header['count']) {
                throw new RuntimeException('Inconsistent ZIP directory.', 422);
            }
            $comment = $zip->getArchiveComment();
            if ($comment !== '' && $comment !== $sha) {
                throw new RuntimeException('Unexpected archive commit.', 422);
            }
            $manifest = $seen = $paths = [];
            $root = null;
            $expanded = $accepted = $excluded = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                self::remaining($deadline);
                $entry = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
                if (! $entry || ! $zip->getExternalAttributesIndex($i, $os, $attributes) || $entry['encryption_method'] !== 0) {
                    throw new RuntimeException('Unsupported archive.', 422);
                }
                $name = $entry['name'];
                $directory = str_ends_with($name, '/');
                $type = ($attributes >> 16) & 0170000;
                if (! str_contains($name, '/') || ! in_array($type, $directory ? [0, 0040000] : [0, 0100000, 0120000], true) || ($directory && $entry['size'] !== 0)) {
                    throw new RuntimeException('Invalid archive entry.', 422);
                }
                [$prefix, $relative] = explode('/', $name, 2);
                $root ??= $prefix;
                if ($prefix !== $root || ! preg_match('/^(?!\.{1,2}$)[a-zA-Z0-9_.-]{1,255}$/D', $prefix) || isset($seen[$name])) {
                    throw new RuntimeException('Invalid archive structure.', 422);
                }
                $seen[$name] = true;
                if ($relative === '') {
                    continue;
                }
                $path = $directory ? substr($relative, 0, -1) : $relative;
                if (strlen($path) > min(240, $archive['path_bytes'])) {
                    throw new RuntimeException('Path limit exceeded.', 413);
                }
                UploadManifest::registerPath($path, $directory, $paths);
                if (count($paths) > min($limits['entries'], $archive['entries'])) {
                    throw new RuntimeException('Directory limit exceeded.', 413);
                }
                if ($directory) {
                    continue;
                }
                $skip = $type === 0120000 || $this->policy->excludesFile($path);
                $stream = $zip->getStreamIndex($i);
                if (! $stream) {
                    throw new RuntimeException('Unreadable entry.', 422);
                }
                $content = '';
                $size = 0;
                $crc = hash_init('crc32b');
                try {
                    while (! feof($stream)) {
                        self::remaining($deadline);
                        $chunk = fread($stream, 65536);
                        if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                            throw new RuntimeException('Incomplete entry.', 422);
                        }
                        $size += strlen($chunk);
                        $expanded += strlen($chunk);
                        if ($expanded > $archive['expanded_bytes']) {
                            throw new RuntimeException('Expansion limit exceeded.', 413);
                        }
                        hash_update($crc, $chunk);
                        if (! $skip) {
                            $skip = str_contains($chunk, "\0");
                            if (! $skip && $size > $limits['fileBytes']) {
                                throw new RuntimeException('File limit exceeded.', 413);
                            }
                            $content .= $chunk;
                        }
                    }
                } finally {
                    fclose($stream);
                }
                if ($size !== $entry['size'] || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
                    throw new RuntimeException('Corrupt entry.', 422);
                }
                if ($skip || ! mb_check_encoding($content, 'UTF-8')) {
                    $excluded++;

                    continue;
                }
                $accepted += $size;
                if (count($manifest) >= $limits['files'] || $accepted > $limits['bytes'] || $bytes + 2 * $accepted > $archive['temporary_bytes']) {
                    throw new RuntimeException('Snapshot limit exceeded.', 413);
                }
                $target = $dir.'/tree/'.$path;
                $this->files->ensureDirectoryExists(dirname($target), 0700);
                if (file_put_contents($target, $content) !== $size) {
                    throw new RuntimeException('Staging failed.');
                }
                $manifest[] = ['path' => $path, 'hash' => hash('sha256', $content), 'size' => $size];
            }
            if (! $manifest) {
                throw new RuntimeException('No eligible files.', 422);
            }
            usort($manifest, fn ($a, $b) => strcmp($a['path'], $b['path']));

            return [$manifest, $excluded];
        } finally {
            $zip->close();
        }
    }
}
