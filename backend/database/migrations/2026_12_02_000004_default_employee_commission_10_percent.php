<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Setting::set(
            'default_employee_commission_value',
            10,
            'Commission par défaut des employés non commerciaux (%)'
        );

        DB::table('commercials')
            ->where('kind', 'employe')
            ->where('commission_type', 'none')
            ->whereNull('deleted_at')
            ->update([
                'commission_type' => 'percent',
                'commission_value' => 10,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Réversible sans perte : on ne rétrograde pas les fiches déjà configurées.
    }
};
