<?php

namespace App\Http\Requests\Research;

use Illuminate\Foundation\Http\FormRequest;

class StoreAssistedAiEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['evaluator' => ['required', 'string', 'max:128'], 'rubric_version' => ['required', 'string'],
            'answer_id' => ['required', 'uuid'], 'score' => ['required', 'integer', 'in:0,1,2'],
            'fact_coverage' => ['required', 'array', 'list'], 'fact_coverage.*' => ['required', 'boolean'],
            'rationale' => ['required', 'string', 'max:8000'], 'needs_human_review' => ['required', 'boolean'],
            'review_reason' => ['nullable', 'required_if:needs_human_review,true,1', 'string', 'max:8000']];
    }
}
