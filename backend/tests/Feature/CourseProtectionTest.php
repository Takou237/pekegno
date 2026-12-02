<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Country;
use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P8 (retour client du 01/12) : formations protégées. Décocher un pays ne
 * supprime plus la copie d'une agence qui a des inscrits, et une formation qui
 * a des inscrits ne se supprime pas.
 */
class CourseProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Country $cm;

    private Country $ci;

    private Agency $douala;

    private Agency $abidjan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));

        $this->cm = Country::create(['name' => 'Cameroun', 'code' => 'CMR', 'currency_code' => 'XAF']);
        $this->ci = Country::create(['name' => "Côte d'Ivoire", 'code' => 'CIV', 'currency_code' => 'XOF']);
        $this->douala = Agency::factory()->create(['country_id' => $this->cm->id]);
        $this->abidjan = Agency::factory()->create(['country_id' => $this->ci->id]);
    }

    /** Formation déployée au Cameroun et en Côte d'Ivoire : [copie Douala, copie Abidjan]. */
    private function deployedCourse(): array
    {
        $this->postJson('/api/courses', [
            'name' => 'Community Management',
            'price' => 150000,
            'agency_id' => $this->douala->id,
            'target_country_ids' => [$this->cm->id, $this->ci->id],
        ])->assertCreated();

        return [
            Course::where('agency_id', $this->douala->id)->firstOrFail(),
            Course::where('agency_id', $this->abidjan->id)->firstOrFail(),
        ];
    }

    private function enroll(Course $course, string $status = FormationEnrollment::STATUS_ENROLLED): void
    {
        FormationEnrollment::create([
            'course_id' => $course->id,
            'learner_user_id' => User::factory()->create(['role_id' => Role::where('name', 'client')->value('id')])->id,
            'enrolled_at' => now(),
            'status' => $status,
        ]);
    }

    public function test_unchecking_a_country_keeps_the_copy_that_has_learners(): void
    {
        [$douala, $abidjan] = $this->deployedCourse();
        $this->enroll($abidjan);

        $this->putJson("/api/courses/{$douala->id}", ['target_country_ids' => [$this->cm->id]])
            ->assertOk()
            ->assertJsonPath('warnings.0', "La formation de l'agence {$this->abidjan->name} a 1 inscrit(s) : elle est conservée.");

        $this->assertNotSoftDeleted('courses', ['id' => $abidjan->id]);
    }

    public function test_unchecking_a_country_still_removes_an_unused_copy(): void
    {
        [$douala, $abidjan] = $this->deployedCourse();

        $this->putJson("/api/courses/{$douala->id}", ['target_country_ids' => [$this->cm->id]])
            ->assertOk()
            ->assertJsonMissingPath('warnings');

        $this->assertSoftDeleted('courses', ['id' => $abidjan->id]);
    }

    public function test_a_course_with_learners_cannot_be_deleted(): void
    {
        [$douala] = $this->deployedCourse();
        $this->enroll($douala);

        $this->deleteJson("/api/courses/{$douala->id}")->assertStatus(422);
        $this->assertNotSoftDeleted('courses', ['id' => $douala->id]);
    }

    public function test_a_course_whose_enrollments_were_all_cancelled_can_be_archived_but_not_purged(): void
    {
        [$douala] = $this->deployedCourse();
        $this->enroll($douala, FormationEnrollment::STATUS_CANCELLED);

        $this->deleteJson("/api/courses/{$douala->id}")->assertNoContent();
        $this->deleteJson("/api/courses/{$douala->id}/force-delete")->assertStatus(422);
        $this->assertSoftDeleted('courses', ['id' => $douala->id]);
    }
}
