<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P10 (retour client du 01/12) : cachet et signature imprimés sur les factures
 * et reçus, propres à chaque département et chaque agence (images PNG sans
 * fond). Sans image à ce niveau, on reprend celle du pays (direction), puis
 * celle du groupe. Ajouts de colonnes uniquement (PostgreSQL 9.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['agencies', 'departments'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'stamp_url')) {
                    $t->string('stamp_url', 500)->nullable();
                    $t->string('signature_url', 500)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['agencies', 'departments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['stamp_url', 'signature_url']));
        }
    }
};
