<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Certificate extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'certificates';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REVOKED = 'revoked';

    /** Statut calculé (non stocké) : délivré mais dont la validité est dépassée. */
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_REVOKED,
    ];

    /** Durée de validité d'un certificat (retour client du 01/12 : 3 ans). */
    public const VALIDITY_YEARS = 3;

    protected $fillable = [
        'enrollment_id',
        'training_session_id',
        'number',
        'issued_on',
        'expires_on',
        'mention',
        'attendance_rate',
        'status',
        'revoked_reason',
        'file_path',
        'created_by',
    ];

    protected $appends = ['validity_status'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'expires_on' => 'date',
            'attendance_rate' => 'decimal:2',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(FormationEnrollment::class, 'enrollment_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->lt(today());
    }

    /** issued | expired | revoked */
    public function getValidityStatusAttribute(): string
    {
        if ($this->status === self::STATUS_REVOKED) {
            return self::STATUS_REVOKED;
        }

        return $this->isExpired() ? self::STATUS_EXPIRED : self::STATUS_ISSUED;
    }

    public function isValid(): bool
    {
        return $this->getValidityStatusAttribute() === self::STATUS_ISSUED;
    }

    /**
     * Numéro de série : PEK-AAAA-00001 (séquence par année de délivrance).
     * Les anciens numéros CERT-00001 restent valides et vérifiables.
     */
    public static function generateNextNumber(?int $year = null): string
    {
        $year ??= (int) now()->format('Y');
        $prefix = "PEK-{$year}-";

        $last = static::withTrashed()
            ->where('number', 'like', $prefix.'%')
            ->orderByDesc('number')
            ->value('number');

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    public function scopeOfStatus(Builder $query, string $status): Builder
    {
        $today = today()->toDateString();

        return match ($status) {
            self::STATUS_EXPIRED => $query->where('status', self::STATUS_ISSUED)
                ->whereNotNull('expires_on')->where('expires_on', '<', $today),
            self::STATUS_ISSUED => $query->where('status', self::STATUS_ISSUED)
                ->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $today)),
            default => $query->where('status', $status),
        };
    }
}
