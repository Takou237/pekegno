<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Centralise la promotion d'un utilisateur en chef d'agence (is_primary = true)
 * ou chef de département (table department_chiefs + is_department_chief = true),
 * partagée entre la gestion des équipes et les formulaires utilisateurs.
 */
class ChiefAssignmentService
{
    public function promoteToAgencyChief(User $user, string $agencyId): void
    {
        DB::transaction(function () use ($user, $agencyId) {
            $oldChiefAssignment = DB::table('user_assignments')
                ->where('agency_id', $agencyId)
                ->where('is_primary', true)
                ->first();

            DB::table('user_assignments')
                ->where('agency_id', $agencyId)
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            $existing = DB::table('user_assignments')
                ->where('user_id', $user->id)
                ->where('agency_id', $agencyId)
                ->first();

            if ($existing) {
                DB::table('user_assignments')
                    ->where('user_id', $user->id)
                    ->where('agency_id', $agencyId)
                    ->update(['is_primary' => true, 'updated_at' => now()]);
            } else {
                DB::table('user_assignments')->insert([
                    'user_id' => $user->id,
                    'agency_id' => $agencyId,
                    'department_id' => null,
                    'is_primary' => true,
                    'is_department_chief' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($oldChiefAssignment && $oldChiefAssignment->user_id !== $user->id) {
                $oldChief = User::find($oldChiefAssignment->user_id);
                if ($oldChief) {
                    $this->syncChiefRole($oldChief);
                    if (! DB::table('user_assignments')->where('user_id', $oldChief->id)->where('is_primary', true)->exists()) {
                        $this->clearRoleIfOrphaned($oldChief);
                    }
                }
            }
        });
    }

    public function promoteToDepartmentChief(User $user, string $departmentId): void
    {
        $department = Department::findOrFail($departmentId);

        DB::transaction(function () use ($user, $department) {
            $oldChief = DB::table('department_chiefs')
                ->where('department_id', $department->id)
                ->first();

            DB::table('department_chiefs')
                ->where('department_id', $department->id)
                ->delete();

            DB::table('department_chiefs')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'department_id' => $department->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $existing = DB::table('user_assignments')
                ->where('user_id', $user->id)
                ->where('agency_id', $department->agency_id)
                ->first();

            if ($existing) {
                DB::table('user_assignments')
                    ->where('user_id', $user->id)
                    ->where('agency_id', $department->agency_id)
                    ->update([
                        'is_department_chief' => true,
                        'department_id' => $department->id,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('user_assignments')->insert([
                    'user_id' => $user->id,
                    'agency_id' => $department->agency_id,
                    'department_id' => $department->id,
                    'is_primary' => false,
                    'is_department_chief' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($oldChief && $oldChief->user_id !== $user->id) {
                $oldChiefUser = User::find($oldChief->user_id);
                if ($oldChiefUser) {
                    $this->clearRoleIfOrphaned($oldChiefUser);
                }
            }
        });
    }

    private function syncChiefRole(User $user): void
    {
        if (DB::table('user_assignments')->where('user_id', $user->id)->where('is_primary', true)->exists()) {
            $this->syncRole($user, 'responsable-agence');
        } elseif (DB::table('user_assignments')->where('user_id', $user->id)->where('is_department_chief', true)->exists()) {
            $this->syncRole($user, 'responsable-departement');
        }
    }

    private function syncRole(User $user, string $roleName): void
    {
        $roleId = Role::where('name', $roleName)->value('id');
        if ($roleId) {
            $user->update(['role_id' => $roleId]);
        }
    }

    private function clearRoleIfOrphaned(User $user): void
    {
        $stillAgencyChief = DB::table('user_assignments')
            ->where('user_id', $user->id)
            ->where('is_primary', true)
            ->exists();

        $stillDeptChief = DB::table('department_chiefs')
            ->where('user_id', $user->id)
            ->exists();

        if (! $stillAgencyChief && ! $stillDeptChief) {
            $user->update(['role_id' => null]);
        }
    }
}
