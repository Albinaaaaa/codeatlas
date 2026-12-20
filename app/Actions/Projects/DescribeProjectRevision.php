<?php

namespace App\Actions\Projects;

use App\Enums\ProjectSourceType;
use App\Models\IndexRun;
use App\Models\IndexRunStep;
use App\Models\ProjectRevision;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

final class DescribeProjectRevision
{
    public function sourceName(ProjectRevision $revision): ?string
    {
        $metadata = $revision->getAttribute('metadata');

        return match ($revision->source->type) {
            ProjectSourceType::GitHubRepository->value => $this->provenance($revision)[0]['repository'] ?? null,
            ProjectSourceType::LocalDirectory->value => $this->folderName($metadata['source_directory'] ?? null),
            ProjectSourceType::UploadedDirectory->value => $this->folderName($metadata['upload']['folder'] ?? null),
            default => null,
        };
    }

    private function folderName(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? basename(str_replace('\\', '/', rtrim($value, '/\\'))) : null;
    }

    /** @return list<array{repository:string,branch:string,sha:string,associated_at:?string}> */
    public function provenance(ProjectRevision $revision): array
    {
        if ($revision->source->type !== ProjectSourceType::GitHubRepository->value) {
            return [];
        }

        $commits = [];
        foreach ($revision->getAttribute('metadata')['github_imports'] ?? [] as $entry) {
            if (is_array($entry) && is_string($entry['full_name'] ?? null) && is_string($entry['branch'] ?? null)
                && is_string($entry['sha'] ?? null) && preg_match('/\A[0-9a-f]{40}\z/', $entry['sha'])) {
                $commits[] = [
                    'repository' => $entry['full_name'],
                    'branch' => $entry['branch'],
                    'sha' => $entry['sha'],
                    'associated_at' => is_string($entry['imported_at'] ?? null) ? $entry['imported_at'] : null,
                ];
            }
        }
        usort($commits, fn ($a, $b) => [$b['associated_at'], $b['sha'], $b['branch']] <=> [$a['associated_at'], $a['sha'], $a['branch']]);

        return $commits;
    }

    public function hasSnapshot(ProjectRevision $revision): bool
    {
        return $revision->snapshotFingerprint() !== null && Storage::disk('repository_snapshots')
            ->directoryExists('projects/'.$revision->project_id.'/revisions/'.$revision->id);
    }

    /** @return array<string,mixed> */
    public function attempt(IndexRun $run): array
    {
        $waiting = $run->status === 'running' && $run->relationLoaded('steps')
            && $run->steps->isNotEmpty() && $run->steps->every(fn (IndexRunStep $step) => $step->status === 'pending');
        $started = $waiting ? null : $run->getAttribute('started_at');
        $ended = $run->getAttribute('completed_at');

        return [
            'id' => $run->id,
            'status' => $waiting ? 'pending' : $run->status,
            'started_at' => $started instanceof CarbonInterface ? $started->toISOString() : null,
            'completed_at' => $ended instanceof CarbonInterface ? $ended->toISOString() : null,
            'duration_seconds' => $started instanceof CarbonInterface && $ended instanceof CarbonInterface ? max(0, (int) $started->diffInSeconds($ended)) : null,
        ];
    }
}
