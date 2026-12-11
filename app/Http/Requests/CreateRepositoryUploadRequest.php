<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
}
