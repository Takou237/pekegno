<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Case « examen obligatoire pour le certificat » sur la formation (réunion du
 * 23/12), cochée par défaut : la règle actuelle (examen publié = examen à
 * réussir) reste celle de toutes les formations existantes.
 *
 * Migration séparée : `courses` appartient au rôle propriétaire PostgreSQL en
 * production, contrairement aux tables d'examens (voir 2026_12_23_000001).
 * Garde hasColumn : les bases de recette qui ont joué l'ancienne version de
 * 2026_12_23_000001 ont déjà la colonne.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('courses', 'exam_required_for_certificate')) {
            return;
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('exam_required_for_certificate')->default(true);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('courses', 'exam_required_for_certificate')) {
            Schema::table('courses', fn (Blueprint $table) => $table->dropColumn('exam_required_for_certificate'));
        }
    }
};
