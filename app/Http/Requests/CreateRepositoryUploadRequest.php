<?php

namespace App\Http\Requests;

use App\RepositoryScanning\RepositoryFilePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CreateRepositoryUploadRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'],
            'folder' => ['required', 'string', 'max:128'],
            'manifest' => ['required', 'array', 'list', 'max:512'],
        ];
    }

    /** @return list<array{path:string,size:int,sha256:string}> */
    public function manifest(RepositoryFilePolicy $policy): array
    {
        $manifest = $this->validated('manifest');
        Validator::make(['manifest' => $manifest], [
            'manifest.*' => ['required', 'array:path,size,sha256'],
            'manifest.*.path' => ['required', 'string', 'max:240'],
            'manifest.*.size' => ['required', 'integer', 'min:0', 'max:524288'],
            'manifest.*.sha256' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        $destinations = [];
        foreach ($manifest as $index => $file) {
            $path = $file['path'];
            $manifest[$index] = ['path' => $path, 'size' => (int) $file['size'], 'sha256' => $file['sha256']];
            $error = fn () => ValidationException::withMessages(["manifest.$index.path" => 'Excluded, ambiguous or invalid repository path.']);
            if ($policy->excludesFile($path)) {
                throw $error();
            }
            $prefix = '';
            foreach (explode('/', $path) as $segment) {
                if (! preg_match('/\A[A-Za-z0-9._@+() -]+\z/', $segment)
                    || trim($segment) !== $segment || str_ends_with($segment, '.')
                    || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/i', $segment)) {
                    throw $error();
                }
                $prefix = $prefix === '' ? $segment : $prefix.'/'.$segment;
                $key = strtolower($prefix);
                $directory = $prefix !== $path;
                if (isset($destinations[$key]) && (! $directory || $destinations[$key] !== $prefix)) {
                    throw $error();
                }
                $destinations[$key] = $directory ? $prefix : false;
            }
        }
        if (array_sum(array_column($manifest, 'size')) > 16777216) {
            throw ValidationException::withMessages(['manifest' => 'Session exceeds 16 MiB.']);
        }

        return $manifest;
    }
}
