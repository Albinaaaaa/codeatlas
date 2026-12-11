<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateRepositoryUploadRequest;
use App\Models\Project;
use App\Models\RepositoryUpload;
use App\Models\User;
use App\ProjectSources\RepositoryUploadStaging;
use App\RepositoryScanning\RepositoryFilePolicy;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RepositoryUploadController extends Controller
{
    public function store(Project $project, CreateRepositoryUploadRequest $request, RepositoryFilePolicy $policy): JsonResponse
    {
        $manifest = $request->manifest($policy);

        return DB::transaction(function () use ($project, $request, $manifest): JsonResponse {
            User::query()->lockForUpdate()->findOrFail($project->user_id);
            $key = $request->validated('request_key');
            $upload = RepositoryUpload::query()->where('project_id', $project->id)->where('request_key', $key)->lockForUpdate()->first();
            if ($upload !== null) {
                abort_if($upload->expires_at->isPast(), 410);
                abort_if($upload->manifest !== $manifest || $upload->folder !== $request->validated('folder'), 409);

                return $this->progress($upload);
            }
            abort_if(RepositoryUpload::query()->where('user_id', $project->user_id)->count() >= 4, 429, 'Upload quota reached.');
            $upload = RepositoryUpload::query()->create([
                'project_id' => $project->id, 'user_id' => $project->user_id, 'request_key' => $key,
                'folder' => $request->validated('folder'), 'manifest' => $manifest, 'received' => [],
                'state' => 'open', 'expires_at' => now()->addDay(),
            ]);

            return $this->progress($upload, 201);
        });
    }

    public function show(Project $project, int $upload): JsonResponse
    {
        return $this->locked($project, $upload, fn ($session) => $this->progress($session));
    }

    public function files(Project $project, int $upload, Request $request, RepositoryUploadStaging $staging): JsonResponse
    {
        return $this->locked($project, $upload, function ($session) use ($request, $staging): JsonResponse {
            abort_if(array_diff(array_keys($request->allFiles()), ['files']) !== [], 422, 'Unexpected multipart files.');
            $data = $request->validate(['files' => ['required', 'array', 'max:8'], 'files.*' => ['required', 'file']]);
            $staging->receive($session, $data['files']);

            return $this->progress($session);
        });
    }

    public function complete(Project $project, int $upload, RepositoryUploadStaging $staging): JsonResponse
    {
        return $this->locked($project, $upload, function ($session) use ($staging): JsonResponse {
            $staging->complete($session);

            return $this->progress($session);
        });
    }

    public function cancel(Project $project, int $upload, RepositoryUploadStaging $staging): Response
    {
        // Commit expiry first so interrupted cleanup cannot leave a usable partial session.
        $this->locked($project, $upload, fn ($session) => $session->update(['expires_at' => now()]), allowExpired: true);

        return $this->locked($project, $upload, function ($session) use ($staging): Response {
            $staging->remove($session);

            return response()->noContent();
        }, allowExpired: true);
    }

    /**
     * @template T
     *
     * @param  Closure(RepositoryUpload): T  $operation
     * @return T
     */
    private function locked(Project $project, int $id, Closure $operation, bool $allowExpired = false): mixed
    {
        return DB::transaction(function () use ($project, $id, $operation, $allowExpired) {
            $upload = RepositoryUpload::query()->where('project_id', $project->id)->lockForUpdate()->findOrFail($id);
            abort_if(! $allowExpired && $upload->expires_at->isPast(), 410);

            return $operation($upload);
        });
    }

    private function progress(RepositoryUpload $upload, int $status = 200): JsonResponse
    {
        return response()->json($upload->only(['id', 'state', 'folder', 'manifest', 'received', 'expires_at']), $status);
    }
}
