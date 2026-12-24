<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamQuestion extends Model
{
    use HasFactory, HasUuids;

    public const TYPE_SINGLE = 'single';

    public const TYPE_MULTIPLE = 'multiple';

    protected $fillable = [
        'exam_id',
        'position',
        'prompt',
        'type',
        'points',
        'time_limit_seconds',
        'images',
    ];

    protected $attributes = [
        'type' => self::TYPE_SINGLE,
        'points' => 1,
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'points' => 'integer',
            'time_limit_seconds' => 'integer',
            'images' => 'array',
        ];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function choices(): HasMany
    {
        return $this->hasMany(ExamChoice::class, 'question_id')->orderBy('position');
    }
}
