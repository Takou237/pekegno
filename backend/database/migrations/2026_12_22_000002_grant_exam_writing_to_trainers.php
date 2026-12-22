<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le formateur crée et publie les examens des formations qu'il anime, et
 * consulte les certificats (fiche apprenant, PDF de la page Admissions).
 */
return new class extends Migration
{
    private const PERMISSIONS = ['examens.creer', 'certificats.consulter'];

    public function up(): void
    {
        $roleId = DB::table('roles')->where('name', 'formateur')->value('id');
        if (! $roleId) {
            return;
        }

        foreach (DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id') as $permissionId) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('name', 'formateur')->value('id');
        $permissionIds = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table('role_permission')
            ->where('role_id', $roleId)
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }
};
