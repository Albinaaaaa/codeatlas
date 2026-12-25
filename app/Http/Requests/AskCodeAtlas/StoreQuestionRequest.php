<?php

namespace App\Http\Requests\AskCodeAtlas;

use App\AskCodeAtlas\ProductModelCatalog;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && Gate::allows('view', $project);
    }

    protected function prepareForValidation(): void
    {
        if ($this->missing('retrieval_method')) {
            $this->merge(['retrieval_method' => config('codeatlas.ask.default_retrieval_method')]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(ProductModelCatalog $catalog): array
    {
        $project = $this->route('project');
        $projectId = $project instanceof Project ? $project->id : null;

        return [
            'revision_id' => ['required', 'integer', Rule::exists('project_revisions', 'id')->where('project_id', $projectId)],
            'question' => ['required', 'string', 'max:4000'],
            'model' => ['required', 'string', Rule::in($catalog->ids())],
            'provider' => ['sometimes', 'required', 'string', Rule::in(['ollama', 'groq'])],
            'external_consent' => ['sometimes', 'boolean:strict'],
            'consent_version' => ['sometimes', 'string', 'max:40'],
            'retrieval_method' => ['required', 'string', Rule::in([...config('thesis.methods', []), 'smart'])],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
