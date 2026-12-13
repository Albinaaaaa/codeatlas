<?php

namespace App\ProjectSources;

use App\Models\RepositoryUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class RepositoryUploadStaging
{
    /** @param array<int, UploadedFile> $files */
    public function receive(RepositoryUpload $upload, array $files): void
    {
        abort_unless($upload->state === 'open', 409, 'Session is already complete.');
        $manifest = $upload->manifest;
        $bytes = 0;
        foreach ($files as $slot => $file) {
            $entry = $manifest[$slot] ?? null;
            $path = $file->getPathname();
            $size = filesize($path);
            if ($entry === null || $size !== $entry['size'] || ($bytes += $size) > UploadManifest::BATCH_BYTES
                || is_link($path) || hash_file('sha256', $path) !== $entry['sha256']) {
                throw ValidationException::withMessages(['files' => 'Unknown slot, conflicting bytes or batch limit exceeded.']);
            }
        }

        $disk = Storage::disk('repository_uploads');
        $received = $upload->received;
        foreach ($files as $slot => $file) {
            $key = $upload->id.'/'.$slot;
            abort_if(is_link($disk->path((string) $upload->id)) || is_link($disk->path($key)), 409, 'Invalid staging entry.');
            if (! in_array($slot, $received, true)) {
                $stream = fopen($file->getPathname(), 'rb');
                try {
                    $disk->put($key, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $received[] = $slot;
            }
        }
        sort($received);
        $upload->update(['received' => $received]);
    }

    public function complete(RepositoryUpload $upload): void
    {
        abort_if($upload->state === 'published', 409);
        abort_if(count($upload->manifest) !== count($upload->received), 409, 'Files are missing.');
        $directory = Storage::disk('repository_uploads')->path((string) $upload->id);
        abort_if(is_link($directory), 409, 'Invalid staging directory.');
        foreach ($upload->manifest as $slot => $entry) {
            $path = $directory.'/'.$slot;
            abort_if(is_link($path) || ! is_file($path) || filesize($path) !== $entry['size']
                || hash_file('sha256', $path) !== $entry['sha256'], 409, 'Staged content failed verification.');
        }
        $upload->update(['state' => 'ready']);
    }

    public function remove(RepositoryUpload $upload): void
    {
        abort_if($upload->state === 'published', 409);
        $this->removeFiles($upload);
        $upload->delete();
    }

    public function removeFiles(RepositoryUpload $upload): void
    {
        $disk = Storage::disk('repository_uploads');
        abort_if(is_link($disk->path((string) $upload->id)), 409, 'Invalid staging directory.');
        $disk->deleteDirectory((string) $upload->id);
    }

    public function prune(): int
    {
        $ids = RepositoryUpload::query()->where('state', '!=', 'published')->where('expires_at', '<=', now())->orderBy('expires_at')->limit(50)->pluck('id');
        $removed = 0;
        foreach ($ids as $id) {
            $removed += DB::transaction(function () use ($id): int {
                $upload = RepositoryUpload::query()->lockForUpdate()->find($id);
                if ($upload === null || $upload->state === 'published' || $upload->expires_at->isFuture()) {
                    return 0;
                }
                $this->remove($upload);

                return 1;
            });
        }

        return $removed;
    }
}
