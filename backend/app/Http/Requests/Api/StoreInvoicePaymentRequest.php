<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreInvoicePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'string', \App\Support\PaymentMethods::rule()],
            'is_advance' => ['sometimes', 'boolean'],
            'paid_at' => ['nullable', 'date'],
            'received_at' => ['nullable', 'date'],
            'date_override_reason' => ['nullable', 'string', 'max:500'],
            'comment' => ['nullable', 'string', 'max:500'],
            'treasury_account_id' => ['nullable', 'uuid', 'exists:treasury_accounts,id'],
            // P11 : numéro de transaction obligatoire en mobile money, jamais réutilisé.
            'transaction_reference' => \App\Support\TransactionReference::rules(fn () => $this->input('payment_method')),
        ];
    }

    public function messages(): array
    {
        return [
            'transaction_reference.required' => \App\Support\TransactionReference::message(),
            'amount.min' => 'Le montant doit être supérieur à 0.',
            'payment_method.in' => 'Le mode de paiement doit être cash, om, momo, wave, moov ou bank (le mode « mobile » générique ne permet pas de choisir la caisse).',
        ];
    }
}
