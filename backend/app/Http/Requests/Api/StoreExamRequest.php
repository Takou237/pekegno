<?php

namespace App\Http\Requests\Api;

use App\Models\ExamQuestion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('examens.creer') ?? false;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'pass_score' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.prompt' => ['required', 'string'],
            'questions.*.type' => ['required', Rule::in([ExamQuestion::TYPE_SINGLE, ExamQuestion::TYPE_MULTIPLE])],
            'questions.*.points' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.choices' => ['required', 'array', 'min:2'],
            'questions.*.choices.*.label' => ['required', 'string'],
            'questions.*.choices.*.is_correct' => ['sometimes', 'boolean'],
        ];
    }
}
