<?php

namespace App\Models;

use App\Support\GroupCurrency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use HasUuids;

    public const VALIDATION_PENDING = 'pending';

    public const VALIDATION_VALIDATED = 'validated';

    public const VALIDATION_REJECTED = 'rejected';

    public const VALIDATION_STATUSES = [
        self::VALIDATION_PENDING,
        self::VALIDATION_VALIDATED,
        self::VALIDATION_REJECTED,
    ];

    protected $fillable = [
        'number',
        'agency_id',
        'client_id',
        'contract_id',
        'client_name',
        'client_was_created',
        'commercial_id',
        'seller_user_id',
        'created_by',
        'invoice_date',
        'due_date',
        'payment_type',
        'payer_phone',
        'total_amount',
        'amount_paid',
        'declared_advance',
        'discount',
        'vat_rate',
        'status',
        'validation_status',
        'validated_by',
        'validated_at',
        'rejection_reason',
        'source',
        'commission_amount',
        'points_awarded',
        'comment',
        'cancelled_at',
    ];

    // `is_cancelled` : le front distingue « annulée » de « rejetée » et masque le
    // bloc « Validée par … » ; sans lui, l'API ne renvoyait que `status`.
    protected $appends = ['balance_due', 'vat_amount', 'agency_snapshot', 'client_label', 'currency_code', 'is_cancelled'];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'datetime',
            'due_date' => 'date',
            'cancelled_at' => 'datetime',
            'client_was_created' => 'boolean',
            'validated_at' => 'datetime',
            'total_amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'declared_advance' => 'decimal:2',
            'discount' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'points_awarded' => 'integer',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Commercial::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    public function points(): HasMany
    {
        return $this->hasMany(CommercialPoint::class);
    }

    public function commissionPayments(): HasMany
    {
        return $this->hasMany(CommissionPayment::class);
    }

    /**
     * P23 (retour du 01/12) : un paiement (preuve) attend la validation de la
     * caissière. Tant que c'est le cas, aucun autre paiement n'est accepté sur
     * la vente : sinon le même montant peut être encaissé deux fois.
     */
    public function hasPendingPayment(): bool
    {
        return $this->paymentProofs()->where('status', PaymentProof::STATUS_PENDING)->exists();
    }

    public const PENDING_PAYMENT_MESSAGE = 'Un paiement de cette vente attend déjà la validation de la caissière : il doit être validé ou rejeté avant d\'en enregistrer un autre.';

    public function paymentProofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class);
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Factures entrées en comptabilité (validation_status = validated).
     * Utilisé par les agrégats/CA pour exclure pending et rejected.
     */
    public function scopeValidated(Builder $query): Builder
    {
        return $query->where('validation_status', self::VALIDATION_VALIDATED);
    }

    public function getBalanceDueAttribute(): float
    {
        return round(max(0, (float) $this->total_amount - (float) $this->amount_paid), 2);
    }

    public function getVatAmountAttribute(): float
    {
        $afterDiscount = (float) $this->total_amount / (1 + (float) $this->vat_rate / 100);

        return round((float) $this->total_amount - $afterDiscount, 2);
    }

    public function getIsCancelledAttribute(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Nom affiché du client : nom libre (client hors base) sinon client lié.
     */
    public function getClientLabelAttribute(): ?string
    {
        if ($this->client_name) {
            return $this->client_name;
        }

        $client = $this->client;

        if (! $client) {
            return null;
        }

        return trim("{$client->first_name} {$client->last_name}") ?: $client->email;
    }

    /**
     * Monnaie de la facture : celle du pays de son agence.
     */
    public function getCurrencyCodeAttribute(): string
    {
        return GroupCurrency::currencyForAgency($this->agency_id);
    }

    /**
     * Snapshot des informations d'agence pour l'impression (choix plan §4.8 : jointure + accesseur).
     */
    public function getAgencySnapshotAttribute(): ?array
    {
        $agency = $this->agency;

        if (! $agency) {
            return null;
        }

        return [
            'name' => $agency->name,
            'code' => $agency->code,
            'city' => $agency->city,
            'address' => $agency->address,
            'phone' => $agency->phone,
            'email' => $agency->email,
        ];
    }

    /**
     * Déduit le statut de amount_paid vs total_amount (règle métier du plan §2.4).
     */
    public function refreshStatus(): void
    {
        $this->status = match (true) {
            $this->cancelled_at !== null => 'cancelled',
            (float) $this->amount_paid >= (float) $this->total_amount => 'paid',
            (float) $this->amount_paid > 0 => 'partial',
            default => 'unpaid',
        };
    }
}
