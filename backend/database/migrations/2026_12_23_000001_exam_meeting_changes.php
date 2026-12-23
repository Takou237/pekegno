<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réunion du 23/12 sur les examens :
 * - durée d'examen facultative (duration_minutes / deadline_at nullables) ;
 * - temps par question (time_limit_seconds) et déroulé question par question
 *   (current_position / question_started_at sur la tentative) ;
 * - images sur les questions et les réponses (listes d'URL en JSON).
 *
 * Ne touche qu'aux tables d'examens : en production elles appartiennent à
 * l'utilisateur applicatif (créées le 23/12 avec lui), alors que `courses`
 * appartient au rôle propriétaire. La case « examen obligatoire » de la
 * formation est donc dans une migration à part (2026_12_23_000003).
 *
 * Compatible PostgreSQL 9.6 : pas de ->change() sur pgsql (SQL écrit à la main).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exams ALTER COLUMN duration_minutes DROP NOT NULL');
            DB::statement('ALTER TABLE exams DROP CONSTRAINT IF EXISTS exams_duration_check');
            DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_duration_check CHECK (duration_minutes IS NULL OR duration_minutes >= 1)');
            DB::statement('ALTER TABLE exam_attempts ALTER COLUMN deadline_at DROP NOT NULL');
        } else {
            Schema::table('exams', fn (Blueprint $table) => $table->unsignedInteger('duration_minutes')->nullable()->change());
            Schema::table('exam_attempts', fn (Blueprint $table) => $table->timestamp('deadline_at')->nullable()->change());
        }

        Schema::table('exam_questions', function (Blueprint $table) {
            $table->unsignedInteger('time_limit_seconds')->nullable();
            $table->json('images')->nullable();
        });

        Schema::table('exam_choices', function (Blueprint $table) {
            $table->json('images')->nullable();
        });

        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->unsignedInteger('current_position')->nullable();
            $table->timestamp('question_started_at')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exam_questions ADD CONSTRAINT exam_questions_time_limit_check CHECK (time_limit_seconds IS NULL OR time_limit_seconds >= 5)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exam_questions DROP CONSTRAINT IF EXISTS exam_questions_time_limit_check');
        }

        Schema::table('exam_attempts', fn (Blueprint $table) => $table->dropColumn(['current_position', 'question_started_at']));
        Schema::table('exam_choices', fn (Blueprint $table) => $table->dropColumn('images'));
        Schema::table('exam_questions', fn (Blueprint $table) => $table->dropColumn(['time_limit_seconds', 'images']));
        // duration_minutes / deadline_at restent nullables : des examens sans durée peuvent exister.
    }
};
