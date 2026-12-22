<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const PERMISSIONS = [
        'examens.consulter' => 'Consulter : les examens',
        'examens.creer' => 'Créer : les examens',
    ];

    public function up(): void
    {
        if (DB::table('roles')->doesntExist()) {
            return;
        }

        foreach (self::PERMISSIONS as $name => $description) {
            if (DB::table('permissions')->where('name', $name)->doesntExist()) {
                DB::table('permissions')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $name,
                    'description' => $description,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $this->grantFrom('presences.consulter', 'examens.consulter');
        $this->grantFrom('presences.creer', 'examens.creer');
    }

    private function grantFrom(string $sourcePermission, string $targetPermission): void
    {
        $sourceId = DB::table('permissions')->where('name', $sourcePermission)->value('id');
        $targetId = DB::table('permissions')->where('name', $targetPermission)->value('id');

        if (! $sourceId || ! $targetId) {
            return;
        }

        $roleIds = DB::table('role_permission')->where('permission_id', $sourceId)->pluck('role_id');

        foreach ($roleIds as $roleId) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $targetId,
            ]);
        }
    }

    public function down(): void
    {
        // Pas de retrait : le RoleSeeder accorde aussi ces droits.
    }
};
