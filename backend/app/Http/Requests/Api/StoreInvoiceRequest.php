<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'agency_id' => ['nullable', 'uuid', 'exists:agencies,id'],
            'client_id' => ['nullable', 'uuid', 'exists:users,id'],
            'client_name' => ['nullable', 'string', 'max:255'],
            'commercial_id' => ['nullable', 'uuid', \App\Services\CommercialProfileService::commercialOrUserRule()],
            'seller_user_id' => ['nullable', 'uuid', 'exists:users,id'],
            'invoice_date' => ['nullable', 'date'],
            'date_override_reason' => ['nullable', 'string', 'max:500'],
            // P9 : une vente avec encaissement a toujours un mode de paiement (plus de défaut « espèces »).
            'payment_type' => [\Illuminate\Validation\Rule::requiredIf(fn () => (float) $this->input('advance', 0) > 0), 'nullable', 'string', \App\Support\PaymentMethods::rule()],
            'payer_phone' => ['nullable', 'required_if:payment_type,om,momo,wave', 'string', 'max:50'],
            // P11 : numéro de transaction obligatoire en mobile money dès qu'une avance est encaissée.
            'transaction_reference' => \App\Support\TransactionReference::rules(fn () => $this->input('payment_type'), fn () => (float) $this->input('advance', 0) > 0),
            'comment' => ['nullable', 'string', 'max:1000'],
            'advance' => ['nullable', 'numeric', 'min:0.01'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.service_id' => ['nullable', 'uuid', 'exists:services,id'],
            'items.*.product_id' => ['nullable', 'uuid', 'exists:products,id'],
            // Formation (inscription créée pour le client) et package du catalogue.
            'items.*.course_id' => ['nullable', 'uuid', 'exists:courses,id'],
            'items.*.package_id' => ['nullable', 'uuid', 'exists:subscription_packs,id'],
            'items.*.label' => ['required_without_all:items.*.service_id,items.*.product_id,items.*.course_id,items.*.package_id', 'nullable', 'string', 'max:255'],
            'items.*.unit_price' => ['required_if:items.*.pass_tier,null', 'numeric', 'min:0'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.pass_tier' => ['nullable', 'in:classique,premium,vip'],
            // T8.1 — catégorie (rubrique) obligatoire sur chaque ligne : elle est
            // déduite du service/produit, sinon choisie explicitement.
            'items.*.category_id' => ['nullable', 'uuid', 'exists:categories,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'La facture doit contenir au moins une ligne.',
            'items.*.label.required_without' => 'Chaque ligne doit avoir un libellé ou un service.',
            'items.*.quantity.min' => 'La quantité doit être d\'au moins 1.',
            'items.*.pass_tier.in' => 'Le pass doit être classique, premium ou vip.',
            'payer_phone.required_if' => 'Le numéro ayant payé est obligatoire pour un règlement Orange Money, MoMo ou Wave.',
            'items.*.category_id.exists' => "La catégorie choisie n'existe pas.",
            'transaction_reference.required' => \App\Support\TransactionReference::message(),
            'payment_type.required' => 'Choisissez le mode de paiement (espèces, Orange Money, MTN MoMo, Wave…).',
            'advance.min' => "L'avance doit être supérieure à 0 FCFA.",
        ];
    }
}
