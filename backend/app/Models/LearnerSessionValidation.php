<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class LearnerSessionValidation extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'learner_session_validations';

    protected $fillable = [
        'learner_user_id',
        'training_session_id',
        'content',
        'satisfaction',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'satisfaction' => 'integer',
            'validated_at' => 'datetime',
        ];
    }

    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'learner_user_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }
}
