<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const ACTION_LABELS = [
        'consulter' => 'Consulter',
        'creer' => 'Créer',
        'modifier' => 'Modifier',
        'supprimer' => 'Supprimer',
        'valider' => 'Valider',
        'encaisser' => 'Encaisser',
        'exporter' => 'Exporter',
    ];

    /**
     * Droits entrees.* : chaque rôle qui détient depenses.X reçoit entrees.X
     * (la caissière saisit et encaisse, les chefs valident). Rejouable.
     */
    public function up(): void
    {
        $now = now();

        foreach (self::ACTION_LABELS as $action => $label) {
            $name = "entrees.$action";
            if (! DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $name,
                    'description' => "$label : les entrées d'argent",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $incomePermissionId = DB::table('permissions')->where('name', $name)->value('id');
            $roleIds = DB::table('role_permission')
                ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                ->where('permissions.name', "depenses.$action")
                ->pluck('role_permission.role_id');

            foreach ($roleIds as $roleId) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $incomePermissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('name', 'like', 'entrees.%')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
