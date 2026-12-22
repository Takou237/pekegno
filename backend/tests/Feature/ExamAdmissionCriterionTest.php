<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Attendance;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\CertificateService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamAdmissionCriterionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $trainerUser;

    private Course $course;

    private TrainingSession $session;

    private User $awa;

    private User $jean;

    private FormationEnrollment $awaEnrollment;

    private FormationEnrollment $jeanEnrollment;

    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);
        $this->trainerUser = User::factory()->create(['role_id' => Role::where('name', 'formateur')->value('id')]);
        $trainer = Trainer::create([
            'user_id' => $this->trainerUser->id,
            'first_name' => 'Paul',
            'last_name' => 'Formateur',
            'email' => $this->trainerUser->email,
            'is_active' => true,
        ]);

        $country = \App\Models\Country::create([
            'name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF', 'exchange_rate' => 1.0, 'phone_code' => '237',
        ]);
        $agency = Agency::create([
            'name' => 'Douala', 'code' => 'DLA', 'country_id' => $country->id, 'country' => 'Cameroun', 'city' => 'Douala',
        ]);
        $this->course = Course::factory()->create(['name' => 'Community Management']);
        $this->session = TrainingSession::create([
            'course_id' => $this->course->id,
            'agency_id' => $agency->id,
            'trainer_id' => $trainer->id,
            'start_at' => now()->subDays(10),
            'end_at' => now()->addDay(),
        ]);

        $this->awa = User::factory()->create(['first_name' => 'Awa', 'last_name' => 'Diop']);
        $this->jean = User::factory()->create(['first_name' => 'Jean', 'last_name' => 'Mbarga']);

        foreach (['awa' => $this->awa, 'jean' => $this->jean] as $key => $learner) {
            $enrollment = FormationEnrollment::create([
                'course_id' => $this->course->id,
                'learner_user_id' => $learner->id,
                'enrolled_at' => now()->subDays(20),
                'status' => FormationEnrollment::STATUS_COMPLETED,
            ]);
            if ($key === 'awa') {
                $this->awaEnrollment = $enrollment;
            } else {
                $this->jeanEnrollment = $enrollment;
            }
            SessionParticipant::create([
                'training_session_id' => $this->session->id,
                'formation_enrollment_id' => $enrollment->id,
                'status' => 'enrolled',
            ]);
        }

        foreach ([$this->awa, $this->jean] as $learner) {
            Attendance::create([
                'training_session_id' => $this->session->id,
                'learner_user_id' => $learner->id,
                'session_date' => now()->subDays(5)->toDateString(),
                'status' => 'present',
                'recorded_by' => $this->admin->id,
                'recorded_at' => now(),
            ]);
        }
    }

    private function publishedExam(array $attributes = []): Exam
    {
        return Exam::create(array_merge([
            'course_id' => $this->course->id,
            'title' => 'Examen final',
            'duration_minutes' => 30,
            'pass_score' => 50,
            'max_attempts' => 1,
            'status' => Exam::STATUS_PUBLISHED,
        ], $attributes));
    }

    private function attempt(Exam $exam, User $learner, ?float $score, bool $passed): ExamAttempt
    {
        return ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $learner->id,
            'attempt_number' => 1,
            'started_at' => now()->subHour(),
            'deadline_at' => now(),
            'submitted_at' => now(),
            'score' => $score,
            'passed' => $passed,
        ]);
    }

    private function url(string $suffix = 'admissions'): string
    {
        return "/api/training-sessions/{$this->session->id}/{$suffix}";
    }

    public function test_automatic_admission_refused_without_exam_success(): void
    {
        $this->exam = $this->publishedExam();
        $this->attempt($this->exam, $this->awa, 80.0, true);
        $this->attempt($this->exam, $this->jean, 20.0, false);

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 1);

        $this->assertNotNull(SessionParticipant::where('formation_enrollment_id', $this->awaEnrollment->id)->value('admitted_at'));
        $this->assertNull(SessionParticipant::where('formation_enrollment_id', $this->jeanEnrollment->id)->value('admitted_at'));
    }

    public function test_admission_succeeds_with_presence_and_exam_pass(): void
    {
        $exam = $this->publishedExam();
        $this->attempt($exam, $this->awa, 50.0, true);

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 1);

        $row = collect($this->actingAs($this->admin)->getJson($this->url())->json('participants'))
            ->firstWhere('learner.first_name', 'Awa');
        $this->assertSame(1, $row['exam_status']['published']);
        $this->assertSame(1, $row['exam_status']['passed']);
        $this->assertTrue($row['exam_status']['all_passed']);
        $this->assertEquals(50.0, $row['exam_status']['best_scores'][$exam->id]);
    }

    public function test_without_published_exam_behaviour_is_unchanged(): void
    {
        $this->publishedExam(['status' => Exam::STATUS_DRAFT]);

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 2);

        $row = collect($this->actingAs($this->admin)->getJson($this->url())->json('participants'))
            ->firstWhere('learner.first_name', 'Awa');
        $this->assertSame(0, $row['exam_status']['published']);
        $this->assertTrue($row['exam_status']['all_passed']);
    }

    public function test_manual_admission_refused_with_exam_reason_and_payload_shows_status(): void
    {
        $exam = $this->publishedExam(['title' => 'Examen réseaux sociaux']);
        $this->attempt($exam, $this->awa, 30.0, false);

        $response = $this->actingAs($this->trainerUser)
            ->putJson($this->url(), ['mode' => 'manual', 'admitted' => [$this->awaEnrollment->id]])
            ->assertStatus(422);
        $this->assertStringContainsString('Examen non réussi : Examen réseaux sociaux', $response->json('message'));

        $row = collect($this->actingAs($this->admin)->getJson($this->url())->json('participants'))
            ->firstWhere('learner.first_name', 'Awa');
        $this->assertFalse($row['exam_status']['all_passed']);
        $this->assertEquals(30.0, $row['exam_status']['best_scores'][$exam->id]);
        $this->assertContains('Examen non réussi : Examen réseaux sociaux', $row['admission_blockers']);
        $this->assertContains('Examen non réussi : Examen réseaux sociaux', $row['certificate_blockers']);
    }

    public function test_certificate_blockers_include_exam_reason(): void
    {
        $exam = $this->publishedExam(['title' => 'Examen final']);
        $service = app(CertificateService::class);

        $blockers = $service->certificateBlockers($this->awaEnrollment, true);
        $this->assertContains('Examen non réussi : Examen final', $blockers);

        $status = $service->examStatus($this->awaEnrollment);
        $this->assertSame(1, $status['published']);
        $this->assertSame(0, $status['passed']);
        $this->assertNull($status['best_scores'][$exam->id]);
        $this->assertFalse($status['all_passed']);
    }

    public function test_already_issued_certificate_is_never_removed(): void
    {
        $this->exam = $this->publishedExam();
        $this->attempt($this->exam, $this->awa, 100.0, true);
        $this->attempt($this->exam, $this->jean, 100.0, true);

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk();
        $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertOk()->assertJsonPath('created', 2);

        // Un nouvel examen publié échoue : le certificat déjà délivré reste en place.
        $newExam = $this->publishedExam(['title' => 'Nouvel examen']);
        $this->attempt($newExam, $this->awa, 0.0, false);

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk();
        $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertOk();

        $this->assertSame(2, Certificate::count());
        $this->assertNotNull(SessionParticipant::where('formation_enrollment_id', $this->awaEnrollment->id)->value('admitted_at'));
    }
}
