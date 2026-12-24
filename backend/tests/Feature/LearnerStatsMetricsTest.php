<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\FormationEnrollment;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Métriques de la fiche apprenant (audit du 23/12) : inscriptions comptées une
 * fois, retards = présence, heures sans double compte, périmètre formateur,
 * montants payés / facturés réels.
 */
class LearnerStatsMetricsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $learner;

    private User $trainerUser;

    private Course $course;

    private CourseModule $module;

    private TrainingSession $mySession;

    private TrainingSession $otherSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);
        $this->learner = User::factory()->create(['role_id' => Role::where('name', 'client')->value('id')]);
        $this->trainerUser = User::factory()->create(['role_id' => Role::where('name', 'formateur')->value('id')]);
        $trainer = Trainer::create(['user_id' => $this->trainerUser->id, 'first_name' => 'Paul', 'last_name' => 'Formateur', 'email' => $this->trainerUser->email, 'is_active' => true]);

        $this->course = Course::factory()->create(['price' => 100000, 'duration_hours' => 20]);
        $this->module = CourseModule::create(['course_id' => $this->course->id, 'name' => 'Module 1', 'duration_hours' => 4]);

        // Report de session : même inscription, ancienne session (autre
        // formateur, annulée pour lui) puis session de Paul.
        $this->otherSession = TrainingSession::create(['course_id' => $this->course->id, 'start_at' => now()->subDays(30), 'end_at' => now()->subDays(25), 'status' => 'completed']);
        $this->mySession = TrainingSession::create(['course_id' => $this->course->id, 'trainer_id' => $trainer->id, 'start_at' => now()->subDays(10), 'end_at' => now()->subDays(5), 'status' => 'completed']);
    }

    private function enroll(string $status = FormationEnrollment::STATUS_ENROLLED): FormationEnrollment
    {
        $enrollment = FormationEnrollment::create([
            'course_id' => $this->course->id, 'learner_user_id' => $this->learner->id,
            'enrolled_at' => now()->subDays(40), 'status' => $status,
        ]);
        SessionParticipant::create(['training_session_id' => $this->otherSession->id, 'formation_enrollment_id' => $enrollment->id, 'status' => 'cancelled']);
        SessionParticipant::create(['training_session_id' => $this->mySession->id, 'formation_enrollment_id' => $enrollment->id, 'status' => 'enrolled']);

        return $enrollment;
    }

    private function attend(TrainingSession $session, string $date, string $status, ?CourseModule $module = null): void
    {
        Attendance::create([
            'training_session_id' => $session->id, 'learner_user_id' => $this->learner->id,
            'session_date' => $date, 'course_module_id' => $module?->id, 'status' => $status,
            'recorded_by' => $this->admin->id, 'recorded_at' => now(),
        ]);
    }

    private function stats(?User $as = null, string $query = ''): array
    {
        return $this->actingAs($as ?? $this->admin)
            ->getJson("/api/learners/{$this->learner->id}/stats{$query}")
            ->assertOk()
            ->json();
    }

    public function test_enrollment_moved_to_another_session_counts_once(): void
    {
        $this->enroll(FormationEnrollment::STATUS_COMPLETED);

        $stats = $this->stats()['stats'];

        $this->assertSame(1, $stats['enrollments_total']);
        $this->assertSame(['enrolled' => 0, 'completed' => 1, 'cancelled' => 0], $stats['enrollments_by_status']);
        $this->assertSame(1, $stats['courses_unique']);
        $this->assertEquals(100, $stats['completion_rate']);
    }

    public function test_completion_rate_ignores_cancelled_enrollments(): void
    {
        $this->enroll(FormationEnrollment::STATUS_COMPLETED);
        $other = Course::factory()->create();
        $session = TrainingSession::create(['course_id' => $other->id, 'start_at' => now()->subDays(3), 'end_at' => now()->subDay()]);
        $cancelled = FormationEnrollment::create(['course_id' => $other->id, 'learner_user_id' => $this->learner->id, 'enrolled_at' => now(), 'status' => FormationEnrollment::STATUS_CANCELLED]);
        SessionParticipant::create(['training_session_id' => $session->id, 'formation_enrollment_id' => $cancelled->id, 'status' => 'cancelled']);

        $stats = $this->stats()['stats'];

        $this->assertSame(2, $stats['enrollments_total']);
        $this->assertSame(1, $stats['enrollments_by_status']['cancelled']);
        $this->assertEquals(100, $stats['completion_rate']); // 1 terminée sur 1 non annulée
        $this->assertSame(1, $stats['courses_unique']);
    }

    public function test_late_counts_as_present_and_hours_are_not_double_counted(): void
    {
        $this->enroll();
        // Même module noté présent deux jours de suite : 4 h, pas 8 h.
        $this->attend($this->mySession, now()->subDays(9)->toDateString(), 'present', $this->module);
        $this->attend($this->mySession, now()->subDays(8)->toDateString(), 'late', $this->module);
        // Deux anciennes présences sans module sur une session terminée : 20 h une fois.
        $this->attend($this->mySession, now()->subDays(7)->toDateString(), 'present');
        $this->attend($this->mySession, now()->subDays(6)->toDateString(), 'present');
        $this->attend($this->mySession, now()->subDays(5)->toDateString(), 'absent');

        $stats = $this->stats()['stats'];

        $this->assertSame(4, $stats['attendance_count']); // retard compris, absence exclue
        $this->assertEquals(24, $stats['hours_completed']); // 4 h module + 20 h formation
    }

    public function test_trainer_only_sees_attendance_of_own_sessions(): void
    {
        $this->enroll();
        $this->attend($this->mySession, now()->subDays(9)->toDateString(), 'present', $this->module);
        // Présence faite avec un autre formateur : invisible pour Paul.
        $this->attend($this->otherSession, now()->subDays(29)->toDateString(), 'present');

        $this->assertSame(2, $this->stats()['stats']['attendance_count']);

        $trainerStats = $this->stats($this->trainerUser, '?as_trainer=1')['stats'];
        $this->assertSame(1, $trainerStats['attendance_count']);
        $this->assertEquals(4, $trainerStats['hours_completed']);
    }

    public function test_paid_and_invoiced_come_from_real_invoices(): void
    {
        $enrollment = $this->enroll();

        // Pas de facture : rien de payé ni facturé, quel que soit le prix catalogue.
        $stats = $this->stats()['stats'];
        $this->assertEquals(0, $stats['total_paid']);
        $this->assertEquals(0, $stats['total_invoiced']);
        $this->assertArrayNotHasKey('total_invested', $stats);

        $invoice = Invoice::create([
            'number' => 'FAC-STAT-1', 'client_name' => 'Apprenant', 'invoice_date' => now()->toDateString(), 'payment_type' => 'cash',
            'total_amount' => 90000, 'amount_paid' => 40000, 'discount' => 0, 'vat_rate' => 0,
            'status' => 'partial', 'validation_status' => Invoice::VALIDATION_VALIDATED,
        ]);
        $enrollment->update(['invoice_id' => $invoice->id]);

        $stats = $this->stats()['stats'];
        $this->assertEquals(90000, $stats['total_invoiced']);
        $this->assertEquals(40000, $stats['total_paid']);

        $invoice->update(['cancelled_at' => now()]);
        $stats = $this->stats()['stats'];
        $this->assertEquals(0, $stats['total_invoiced']);
        $this->assertEquals(0, $stats['total_paid']);
    }

    public function test_recent_enrollments_expose_enrollment_date(): void
    {
        $enrollment = $this->enroll();

        $recent = $this->stats()['recent_enrollments'];

        $this->assertCount(1, $recent);
        $this->assertSame($enrollment->enrolled_at->toISOString(), $recent[0]['enrolled_at']);
    }
}
