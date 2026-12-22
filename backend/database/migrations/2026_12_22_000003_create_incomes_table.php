<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entrées d'argent hors facture (apport, remboursement reçu…), saisies par
     * la caissière et encaissées après validation : pendant des dépenses.
     * agency_id / country_id nullables : entrée de l'Administration.
     */
    public function up(): void
    {
        Schema::create('incomes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 30)->unique(); // ENT-00001
            $table->foreignUuid('agency_id')->nullable()->constrained('agencies')->cascadeOnDelete();
            $table->foreignUuid('country_id')->nullable()->constrained('countries')->nullOnDelete();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignUuid('category_id')->constrained('accounting_categories')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('income_date');
            $table->string('payer', 255)->nullable();
            $table->string('status', 20)->default('draft')
                ->checkIn(['draft', 'submitted', 'approved', 'rejected', 'received', 'closed']);
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignUuid('treasury_account_id')->nullable()->constrained('treasury_accounts')->nullOnDelete();
            $table->string('justification_path', 255)->nullable();
            $table->text('note')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index(['agency_id', 'income_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incomes');
    }
};
