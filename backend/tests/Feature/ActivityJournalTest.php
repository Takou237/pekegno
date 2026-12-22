<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P1 (retour client du 01/12) : « le journal d'activité est vide, je ne peux pas
 * savoir qui a fait quoi ». Toute écriture du personnel laisse une trace ; les
 * actions déjà journalisées en détail ne sont pas doublées.
 */
class ActivityJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);
        Sanctum::actingAs($this->admin);
    }

    public function test_a_write_without_its_own_log_is_journaled_with_who_what_and_agency(): void
    {
        $agency = Agency::factory()->create();
        $trainer = \App\Models\Trainer::create(['agency_id' => $agency->id, 'first_name' => 'Paul', 'last_name' => 'Ndjock', 'is_active' => true]);

        // Aucun journal propre à cette action : le filet `audit.writes` écrit la ligne.
        $this->putJson("/api/trainers/{$trainer->id}", ['bio' => 'Formateur Excel'])->assertOk();

        $log = ActivityLog::where('entity_id', $trainer->id)->sole();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame('updated', $log->action);
        $this->assertSame('trainer', $log->entity_type);
        $this->assertSame($agency->id, $log->agency_id);
        $this->assertSame('Modification — formateur « Paul Ndjock »', $log->description);
        // Le contenu envoyé n'est jamais copié dans le journal.
        $this->assertNull($log->new_values);
    }

    public function test_model_observer_lines_are_readable(): void
    {
        $agency = Agency::factory()->create();
        $department = Department::create(['agency_id' => $agency->id, 'name' => 'Academy', 'type' => Department::TYPE_ACADEMY]);

        $this->putJson("/api/departments/{$department->id}", ['description' => 'Formations'])->assertOk();

        $this->assertSame(
            'Département « Academy » modifié',
            ActivityLog::where('entity_id', $department->id)->where('action', 'updated')->sole()->description
        );
    }

    public function test_an_action_already_journaled_is_not_doubled(): void
    {
        $agency = Agency::factory()->create();

        $this->postJson('/api/prospects', [
            'agency_id' => $agency->id,
            'commercial_id' => $this->admin->id,
            'first_name' => 'Awa',
            'last_name' => 'Diop',
        ])->assertCreated();

        $this->assertSame(1, ActivityLog::where('entity_type', 'prospect')->count());
    }

    public function test_reads_and_failed_writes_are_not_journaled(): void
    {
        $this->getJson('/api/departments')->assertOk();
        $this->postJson('/api/prospects', ['first_name' => ''])->assertStatus(422);

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_a_role_change_shows_old_and_new_role(): void
    {
        $user = User::factory()->create(['role_id' => Role::where('name', 'commercial')->value('id'), 'first_name' => 'Jean', 'last_name' => 'Mbarga']);

        $this->putJson("/api/users/{$user->id}/role", ['role_id' => Role::where('name', 'caissier')->value('id')])->assertOk();

        $log = ActivityLog::where('action', 'role_changed')->sole();
        $this->assertSame('Rôle de Jean Mbarga : commercial → caissier', $log->description);
    }
}
