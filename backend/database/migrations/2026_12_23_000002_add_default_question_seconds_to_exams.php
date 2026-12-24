<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Temps par question réglé une fois pour tout l'examen. Le temps propre à une
 * question (exam_questions.time_limit_seconds) reste prioritaire sur celle-ci.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->unsignedInteger('default_question_seconds')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_default_question_seconds_check CHECK (default_question_seconds IS NULL OR default_question_seconds >= 5)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exams DROP CONSTRAINT IF EXISTS exams_default_question_seconds_check');
        }

        Schema::table('exams', fn (Blueprint $table) => $table->dropColumn('default_question_seconds'));
    }
};
