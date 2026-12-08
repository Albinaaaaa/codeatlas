<?php

namespace App\Http\Requests\Research;

use Illuminate\Foundation\Http\FormRequest;

class ReviewAiEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['decision' => ['required', 'in:accept,correct,uncertain'],
            'score' => ['nullable', 'integer', 'between:0,2'],
            'fact_coverage' => ['sometimes', 'array', 'list', 'max:1000'], 'fact_coverage.*' => ['required', 'boolean'],
            'notes' => ['required_if:decision,correct', 'nullable', 'string', 'max:8000']];
    }
}
