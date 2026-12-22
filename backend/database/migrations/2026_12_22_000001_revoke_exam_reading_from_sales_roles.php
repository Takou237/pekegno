<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les examens affichent les bonnes réponses : les vendeurs, en contact avec les
 * apprenants, ne les consultent pas (la migration 2026_12_21_000003 leur avait
 * accordé ce droit via presences.consulter).
 */
return new class extends Migration
{
    private const ROLES = ['commercial', 'community-manager'];

    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'examens.consulter')->value('id');
        if (! $permissionId) {
            return;
        }

        $roleIds = DB::table('roles')->whereIn('name', self::ROLES)->pluck('id');

        DB::table('role_permission')
            ->where('permission_id', $permissionId)
            ->whereIn('role_id', $roleIds)
            ->delete();
    }

    public function down(): void
    {
        // Pas de retour en arrière : ces rôles ne doivent pas voir les bonnes réponses.
    }
};
