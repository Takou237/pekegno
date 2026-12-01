<?php

namespace App\Http\Requests\Api;

use App\Models\Role;
use App\Support\EmployeeRoles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role?->name, [
            'super-admin',
            'direction-generale', 'directeur',
            'responsable-agence',
        ], true);
    }

    public function rules(): array
    {
        return [
            'role_id' => ['required', 'string', 'exists:roles,id'],
            'agency_id' => ['sometimes', 'nullable', 'uuid', 'exists:agencies,id'],
            'department_id' => ['sometimes', 'nullable', 'uuid', 'exists:departments,id'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $roleName = Role::where('id', $this->input('role_id'))->value('name');

                if (! EmployeeRoles::isAssignable($roleName ?? '', $this->user()?->role?->name)) {
                    $validator->errors()->add(
                        'role_id',
                        'Vous n\'êtes pas autorisé à attribuer ce rôle.'
                    );
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'role_id.required' => 'Le rôle est obligatoire.',
            'role_id.exists' => "Ce rôle n'existe pas.",
        ];
    }
}
