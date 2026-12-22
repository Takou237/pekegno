<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Site client (public.pekegnogroup.com, 02/12) : les formations, produits et
 * services n'y apparaissaient pas, car le drapeau « visible sur le site
 * public » (is_public) valait false par défaut et n'était coché nulle part pour
 * l'existant. Tout ce qui est actif devient visible ; les nouveaux éléments le
 * sont par défaut. On peut toujours décocher un élément dans son formulaire.
 * Rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['services', 'products', 'courses'] as $table) {
            DB::table($table)
                ->where('is_public', false)
                ->whereNull('deleted_at')
                // Les services n'ont pas de statut actif : seule la suppression les retire.
                ->when($table !== 'services', fn ($q) => $q->where('is_active', true))
                ->update(['is_public' => true]);

            // SQLite (tests) ne sait pas modifier un défaut de colonne.
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN is_public SET DEFAULT true");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (['services', 'products', 'courses'] as $table) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN is_public SET DEFAULT false");
            }
        }
    }
};
