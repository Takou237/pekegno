<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Exam extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    protected $fillable = [
        'course_id',
        'title',
        'duration_minutes',
        'default_question_seconds',
        'pass_score',
        'max_attempts',
        'status',
    ];

    protected $attributes = [
        'pass_score' => 50,
        'max_attempts' => 1,
        'status' => self::STATUS_DRAFT,
    ];

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'default_question_seconds' => 'integer',
            'pass_score' => 'decimal:2',
            'max_attempts' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ExamQuestion::class)->orderBy('position');
    }

    /**
     * Déroulé question par question (réunion du 23/12) : dès qu'une question a
     * un temps imparti, l'apprenant voit une question à la fois et ne revient
     * pas en arrière.
     */
    public function isSequential(): bool
    {
        if ($this->default_question_seconds !== null) {
            return true;
        }

        $this->loadMissing('questions');

        return $this->questions->contains(fn (ExamQuestion $q) => $q->time_limit_seconds !== null);
    }

    /**
     * Temps imparti à une question : le sien s'il est renseigné (prioritaire),
     * sinon le temps par question de l'examen, sinon aucun.
     */
    public function questionTimeLimit(ExamQuestion $question): ?int
    {
        return $question->time_limit_seconds ?? $this->default_question_seconds;
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }
}
