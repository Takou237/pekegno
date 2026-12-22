<?php

namespace App\Support;

use App\Models\InvoicePayment;
use App\Models\PaymentProof;
use App\Models\TreasuryAccount;
use Closure;
use Illuminate\Validation\Rule;

/**
 * P11 (retour client du 01/12) : un paiement Orange Money, MTN MoMo, Wave ou
 * Moov (tout moyen de type mobile money) exige le numéro de transaction de
 * l'opérateur. Un numéro déjà utilisé pour le même moyen est refusé : la même
 * capture ne peut pas servir deux fois.
 */
final class TransactionReference
{
    public static function requiredFor(?string $method): bool
    {
        return $method !== null && $method !== ''
            && PaymentMethods::typeOf($method) === TreasuryAccount::TYPE_MOBILE_MONEY;
    }

    /**
     * Règles du champ du numéro de transaction.
     *
     * @param  Closure(): ?string  $method  moyen de paiement saisi
     * @param  Closure(): bool  $collects  un montant est-il encaissé ?
     * @return array<int, mixed>
     */
    public static function rules(Closure $method, ?Closure $collects = null): array
    {
        return [
            Rule::requiredIf(fn () => ($collects === null || $collects()) && self::requiredFor($method())),
            'nullable',
            'string',
            'max:100',
            function (string $attribute, mixed $value, Closure $fail) use ($method) {
                if (is_string($value) && trim($value) !== '' && self::alreadyUsed($method(), $value)) {
                    $fail('Ce numéro de transaction a déjà été utilisé pour un autre paiement.');
                }
            },
        ];
    }

    public static function message(): string
    {
        return 'Le numéro de transaction est obligatoire pour un paiement Orange Money, MTN MoMo, Wave ou Moov.';
    }

    /** Numéro déjà enregistré pour le même moyen (paiement non annulé ou preuve non rejetée). */
    public static function alreadyUsed(?string $method, string $reference): bool
    {
        $key = PaymentMethods::keyFor($method);
        $ref = mb_strtolower(trim($reference));

        $inPayments = InvoicePayment::query()
            ->whereNull('cancelled_at')
            ->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])
            ->get(['payment_method'])
            ->contains(fn ($p) => PaymentMethods::keyFor($p->payment_method) === $key);

        if ($inPayments) {
            return true;
        }

        return PaymentProof::query()
            ->where('status', '!=', PaymentProof::STATUS_REJECTED)
            ->whereRaw('LOWER(TRIM(reference)) = ?', [$ref])
            ->get(['payment_method'])
            ->contains(fn ($p) => PaymentMethods::keyFor($p->payment_method) === $key);
    }
}
