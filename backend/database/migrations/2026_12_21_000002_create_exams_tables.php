<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('course_id');
            $table->string('title');
            $table->unsignedInteger('duration_minutes');
            $table->decimal('pass_score', 5, 2)->default(50);
            $table->unsignedInteger('max_attempts')->default(1);
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->index(['course_id', 'status']);
        });

        Schema::create('exam_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('exam_id');
            $table->unsignedInteger('position')->default(1);
            $table->text('prompt');
            $table->string('type', 20)->default('single');
            $table->unsignedInteger('points')->default(1);
            $table->timestamps();

            $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
            $table->index(['exam_id', 'position']);
        });

        Schema::create('exam_choices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('question_id');
            $table->unsignedInteger('position')->default(1);
            $table->text('label');
            $table->boolean('is_correct')->default(false);
            $table->timestamps();

            $table->foreign('question_id')->references('id')->on('exam_questions')->cascadeOnDelete();
            $table->index(['question_id', 'position']);
        });

        Schema::create('exam_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('exam_id');
            $table->uuid('learner_user_id');
            $table->unsignedInteger('attempt_number')->default(1);
            $table->timestamp('started_at');
            $table->timestamp('deadline_at');
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamps();

            $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
            $table->foreign('learner_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['exam_id', 'learner_user_id', 'attempt_number'], 'exam_attempt_unique');
        });

        Schema::create('exam_answers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('attempt_id');
            $table->uuid('question_id');
            $table->json('choice_ids');
            $table->timestamps();

            $table->foreign('attempt_id')->references('id')->on('exam_attempts')->cascadeOnDelete();
            $table->foreign('question_id')->references('id')->on('exam_questions')->cascadeOnDelete();
            $table->unique(['attempt_id', 'question_id'], 'exam_answer_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_duration_check CHECK (duration_minutes >= 1)');
            DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_pass_score_check CHECK (pass_score BETWEEN 0 AND 100)');
            DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_max_attempts_check CHECK (max_attempts >= 1)');
            DB::statement("ALTER TABLE exams ADD CONSTRAINT exams_status_check CHECK (status IN ('draft', 'published'))");
            DB::statement('ALTER TABLE exam_questions ADD CONSTRAINT exam_questions_points_check CHECK (points >= 1)');
            DB::statement("ALTER TABLE exam_questions ADD CONSTRAINT exam_questions_type_check CHECK (type IN ('single', 'multiple'))");
            DB::statement('ALTER TABLE exam_attempts ADD CONSTRAINT exam_attempts_score_check CHECK (score IS NULL OR score BETWEEN 0 AND 100)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_answers');
        Schema::dropIfExists('exam_attempts');
        Schema::dropIfExists('exam_choices');
        Schema::dropIfExists('exam_questions');
        Schema::dropIfExists('exams');
    }
};
