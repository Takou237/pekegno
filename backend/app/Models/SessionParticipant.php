<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SessionParticipant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'session_participants';

    protected $fillable = [
        'training_session_id',
        'formation_enrollment_id',
        'status',
        'admitted_at',
        'admitted_by',
        'admission_mode',
        'attendance_rate',
    ];

    public const ADMISSION_MANUAL = 'manual';

    public const ADMISSION_ATTENDANCE = 'attendance';

    protected function casts(): array
    {
        return [
            'admitted_at' => 'datetime',
            'attendance_rate' => 'decimal:2',
        ];
    }

    public function isAdmitted(): bool
    {
        return $this->admitted_at !== null;
    }

    public function admittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admitted_by');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function formationEnrollment(): BelongsTo
    {
        return $this->belongsTo(FormationEnrollment::class, 'formation_enrollment_id');
    }
}
