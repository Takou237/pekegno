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
            'duration_minutes' => ['nullable', 'integer', 'min:1'],
            'default_question_seconds' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:3600'],
            'pass_score' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.prompt' => ['required', 'string'],
            'questions.*.type' => ['required', Rule::in([ExamQuestion::TYPE_SINGLE, ExamQuestion::TYPE_MULTIPLE])],
            'questions.*.points' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.time_limit_seconds' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:3600'],
            'questions.*.images' => ['sometimes', 'nullable', 'array', 'max:5'],
            'questions.*.images.*' => ['string', 'max:2048', 'regex:#^(https?://|/)#'],
            'questions.*.choices' => ['required', 'array', 'min:2'],
            'questions.*.choices.*.label' => ['required', 'string'],
            'questions.*.choices.*.is_correct' => ['sometimes', 'boolean'],
            'questions.*.choices.*.images' => ['sometimes', 'nullable', 'array', 'max:5'],
            'questions.*.choices.*.images.*' => ['string', 'max:2048', 'regex:#^(https?://|/)#'],
        ];
    }
}
