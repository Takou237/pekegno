<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P11 (retour client du 01/12) : numéro de transaction d'un paiement Orange
 * Money / MTN / Wave / Moov, repris de la preuve et imprimé sur le reçu.
 * Ajout de colonne uniquement (PostgreSQL 9.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('invoice_payments', 'reference')) {
                $table->string('reference', 100)->nullable();
                $table->index('reference');
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropIndex(['reference']);
            $table->dropColumn('reference');
        });
    }
};
