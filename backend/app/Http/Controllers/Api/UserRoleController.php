<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AssignRoleRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\ChiefAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

class UserRoleController extends Controller
{
    public function __construct(
        private readonly ChiefAssignmentService $chiefAssignments,
    ) {}

    #[OA\Get(
        path: '/api/users/{user}/roles',
        summary: 'Afficher le rôle d\'un utilisateur',
        tags: ['Utilisateurs - Rôles'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Rôle de l\'utilisateur'),
        ]
    )]
    public function show(User $user): JsonResponse
    {
        return response()->json($user->load('role'));
    }

    #[OA\Put(
        path: '/api/users/{user}/roles',
        summary: 'Attribuer un rôle à un utilisateur',
        tags: ['Utilisateurs - Rôles'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['role_id'],
                properties: [
                    new OA\Property(property: 'role_id', type: 'string', format: 'uuid'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Rôle assigné'),
            new OA\Response(response: 422, description: 'Erreur de validation'),
        ]
    )]
    public function update(User $user, AssignRoleRequest $request): JsonResponse
    {
        $roleId = $request->validated('role_id');
        $role = Role::find($roleId);
        $oldRole = $user->role?->name;

        if ($role && $role->name === 'client') {
            return response()->json([
                'message' => 'Le rôle client est attribué via l\'inscription publique ou la page Clients.',
            ], 422);
        }

        if ($role && $role->name === 'responsable-agence') {
            $agencyId = $request->validated('agency_id')
                ?? DB::table('user_assignments')->where('user_id', $user->id)->value('agency_id');
            if (! $agencyId) {
                return response()->json([
                    'message' => 'L\'agence est obligatoire pour attribuer le rôle de chef d\'agence.',
                ], 422);
            }
            $user->update(['role_id' => $roleId]);
            $this->chiefAssignments->promoteToAgencyChief($user, $agencyId);

            $this->logRoleChange($user, $oldRole, $role?->name);

            return response()->json($user->fresh()->load('role'));
        }

        if ($role && $role->name === 'responsable-departement') {
            $departmentId = $request->validated('department_id')
                ?? DB::table('user_assignments')->where('user_id', $user->id)->whereNotNull('department_id')->value('department_id');
            if (! $departmentId) {
                return response()->json([
                    'message' => 'Le département est obligatoire pour attribuer le rôle de chef de département.',
                ], 422);
            }
            $user->update(['role_id' => $roleId]);
            $this->chiefAssignments->promoteToDepartmentChief($user, $departmentId);

            $this->logRoleChange($user, $oldRole, $role?->name);

            return response()->json($user->fresh()->load('role'));
        }

        $user->update(['role_id' => $roleId]);
        $this->logRoleChange($user, $oldRole, $role?->name);

        return response()->json($user->fresh()->load('role'));
    }

    /** P1 : un changement de rôle apparaît au journal (ancien → nouveau). */
    private function logRoleChange(User $user, ?string $oldRole, ?string $newRole): void
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->email;

        app(\App\Services\ActivityLogger::class)->log(
            action: 'role_changed',
            entityType: 'user',
            entityId: $user->id,
            description: "Rôle de {$name} : ".($oldRole ?? '—').' → '.($newRole ?? '—'),
            oldValues: ['role' => $oldRole],
            newValues: ['role' => $newRole],
        );
    }
}
