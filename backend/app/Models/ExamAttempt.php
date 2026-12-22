<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamAttempt extends Model
{
    use HasFactory, HasUuids;

    /**
     * La page de l'examen remet les réponses quand le compte à rebours atteint
     * 00:00 : la requête arrive après la limite (latence, horloge du poste).
     */
    public const SUBMISSION_GRACE_SECONDS = 30;

    protected $fillable = [
        'exam_id',
        'learner_user_id',
        'attempt_number',
        'started_at',
        'deadline_at',
        'submitted_at',
        'score',
        'passed',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'submitted_at' => 'datetime',
            'score' => 'decimal:2',
            'passed' => 'boolean',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_user_id');
    }

    public function isPastSubmissionWindow(): bool
    {
        return $this->deadline_at !== null
            && now()->greaterThan($this->deadline_at->copy()->addSeconds(self::SUBMISSION_GRACE_SECONDS));
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ExamAnswer::class, 'attempt_id');
    }
}
