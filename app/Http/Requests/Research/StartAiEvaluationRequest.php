<?php

namespace App\Http\Requests\Research;

use Illuminate\Foundation\Http\FormRequest;

class StartAiEvaluationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->input('mode') === 'assisted') {
            return ['mode' => ['required', 'in:assisted'], 'evaluator' => ['required', 'string', 'max:128']];
        }

        return ['scope' => ['required', 'in:primary,diagnostic'], 'external_opt_in' => ['sometimes', 'boolean'],
            'configuration_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']];
    }
}
