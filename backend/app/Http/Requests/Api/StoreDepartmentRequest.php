<?php

namespace App\Http\Requests\Api;

use App\Models\Department;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        // Rôle autorisé (admin, direction, chef d'agence — DepartmentPolicy::create).
        if (! $user || ! $user->can('create', \App\Models\Department::class)) {
            return false;
        }
        // Hors direction : création limitée aux agences du périmètre.
        if (in_array($user->role?->name, ['super-admin', 'direction-generale', 'directeur'], true)) {
            return true;
        }
        $agencyIds = app(\App\Services\ScopeService::class)->agencyIds($user) ?? [];

        return in_array($this->input('agency_id'), $agencyIds, true);
    }

    public function rules(): array
    {
        return [
            'agency_id' => ['required', 'string', 'exists:agencies,id'],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('departments')->where(fn ($q) => $q->where('agency_id', $this->agency_id)),
            ],
            'type' => Department::typeValidationRule(),
            'description' => ['sometimes', 'nullable', 'string'],
            // P10 : cachet et signature (PNG sans fond) imprimés sur les factures.
            'stamp_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'signature_url' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'agency_id.required' => "L'agence est obligatoire.",
            'agency_id.exists' => "Cette agence n'existe pas.",
            'name.required' => "Le nom du département est obligatoire.",
            'name.unique' => "Un département avec ce nom existe déjà dans cette agence.",
            'type.required' => "Le type du département est obligatoire.",
            'type.in' => "Le type doit être academy, agency, store ou studio.",
        ];
    }
}
