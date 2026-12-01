<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Certificats (retour client du 01/12) :
 * - admission : seul un apprenant ADMIS dans une session a droit au certificat
 *   (choix du formateur, ou critère de présence, ex. 70 %) ;
 * - certificat : session suivie (dates « Du … au … »), validité de 3 ans,
 *   taux de présence retenu à l'admission ;
 * - le chef de département (Academy) délivre et révoque les certificats.
 *
 * Uniquement des ajouts de colonnes (compatible PostgreSQL 9.6). Rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('session_participants', function (Blueprint $table) {
            if (! Schema::hasColumn('session_participants', 'admitted_at')) {
                $table->timestamp('admitted_at')->nullable();
                $table->foreignUuid('admitted_by')->nullable()->constrained('users')->nullOnDelete();
                // manual (choix du formateur) | attendance (critère de présence)
                $table->string('admission_mode', 20)->nullable();
                $table->decimal('attendance_rate', 5, 2)->nullable();
            }
        });

        Schema::table('certificates', function (Blueprint $table) {
            if (! Schema::hasColumn('certificates', 'expires_on')) {
                $table->foreignUuid('training_session_id')->nullable()->constrained('training_sessions')->nullOnDelete();
                $table->date('expires_on')->nullable();
                $table->decimal('attendance_rate', 5, 2)->nullable();
            }
        });

        // Validité de 3 ans pour les certificats déjà délivrés.
        foreach (DB::table('certificates')->whereNull('expires_on')->get(['id', 'issued_on']) as $row) {
            DB::table('certificates')->where('id', $row->id)->update([
                'expires_on' => \Illuminate\Support\Carbon::parse($row->issued_on)->addYears(3)->toDateString(),
            ]);
        }

        $roleId = DB::table('roles')->where('name', 'responsable-departement')->value('id');
        if ($roleId) {
            foreach (['certificats.creer', 'certificats.modifier'] as $name) {
                $permissionId = DB::table('permissions')->where('name', $name)->value('id');
                if ($permissionId) {
                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('training_session_id');
            $table->dropColumn(['expires_on', 'attendance_rate']);
        });

        Schema::table('session_participants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admitted_by');
            $table->dropColumn(['admitted_at', 'admission_mode', 'attendance_rate']);
        });
    }
};
