<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learner_session_validations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('learner_user_id');
            $table->uuid('training_session_id');
            $table->text('content');
            $table->unsignedTinyInteger('satisfaction');
            $table->timestamp('validated_at');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('learner_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('training_session_id')->references('id')->on('training_sessions')->cascadeOnDelete();
            $table->unique(['learner_user_id', 'training_session_id'], 'lsv_learner_session_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE learner_session_validations ADD CONSTRAINT lsv_satisfaction_check CHECK (satisfaction BETWEEN 1 AND 5)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_session_validations');
    }
};
