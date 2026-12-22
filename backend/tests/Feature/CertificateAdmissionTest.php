<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Attendance;
use App\Models\Certificate;
use App\Models\Country;
use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Certificats (retour client du 01/12) : admission par le formateur ou par
 * critère de présence, délivrance réservée aux admis, validité 3 ans,
 * vérification publique par numéro (QR) ou par nom, PDF.
 */
class CertificateAdmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $trainerUser;

    private TrainingSession $session;

    /** @var array<string, User> */
    private array $learners = [];

    /** @var array<string, FormationEnrollment> */
    private array $enrollments = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);

        $country = Country::create(['name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF', 'exchange_rate' => 1.0, 'phone_code' => '237']);
        $agency = Agency::create(['name' => 'Douala', 'code' => 'DLA', 'country_id' => $country->id, 'country' => 'Cameroun', 'city' => 'Douala']);

        $this->trainerUser = User::factory()->create(['role_id' => Role::where('name', 'formateur')->value('id')]);
        $trainer = Trainer::create([
            'user_id' => $this->trainerUser->id,
            'first_name' => 'Paul',
            'last_name' => 'Formateur',
            'email' => $this->trainerUser->email,
            'is_active' => true,
        ]);

        $course = Course::factory()->create(['name' => 'Community Management']);
        $this->session = TrainingSession::create([
            'course_id' => $course->id,
            'agency_id' => $agency->id,
            'trainer_id' => $trainer->id,
            'start_at' => '2026-08-01 09:00:00',
            'end_at' => '2026-08-30 17:00:00',
        ]);

        foreach (['awa' => ['Awa', 'Diop'], 'jean' => ['Jean', 'Mbarga'], 'lea' => ['Léa', 'Ngono']] as $key => [$first, $last]) {
            $this->learners[$key] = User::factory()->create(['first_name' => $first, 'last_name' => $last]);
            $this->enrollments[$key] = FormationEnrollment::create([
                'course_id' => $course->id,
                'learner_user_id' => $this->learners[$key]->id,
                'enrolled_at' => now(),
                // Formation terminée (sans facture = rien à payer) : la procédure
                // de certificat est testée à part (tests « procédure 08/12 »).
                'status' => FormationEnrollment::STATUS_COMPLETED,
            ]);
            SessionParticipant::create([
                'training_session_id' => $this->session->id,
                'formation_enrollment_id' => $this->enrollments[$key]->id,
                'status' => 'enrolled',
            ]);
        }

        // 4 séances : Awa 4/4 (100 %), Jean 3/4 (75 %), Léa 2/4 (50 %).
        $presence = ['awa' => 4, 'jean' => 3, 'lea' => 2];
        foreach (['2026-08-03', '2026-08-10', '2026-08-17', '2026-08-24'] as $i => $date) {
            foreach ($presence as $key => $count) {
                Attendance::create([
                    'training_session_id' => $this->session->id,
                    'learner_user_id' => $this->learners[$key]->id,
                    'session_date' => $date,
                    'status' => $i < $count ? 'present' : 'absent',
                    'recorded_by' => $this->admin->id,
                    'recorded_at' => now(),
                ]);
            }
        }
    }

    private function url(string $suffix = 'admissions'): string
    {
        return "/api/training-sessions/{$this->session->id}/{$suffix}";
    }

    public function test_the_list_shows_attendance_counts_and_rates(): void
    {
        $response = $this->actingAs($this->admin)->getJson($this->url())->assertOk();

        $response->assertJsonPath('seances', 4);
        $rows = collect($response->json('participants'))->keyBy('learner.first_name');
        $this->assertSame(4, $rows['Awa']['present']);
        $this->assertEquals(75, $rows['Jean']['rate']);
        $this->assertEquals(50, $rows['Léa']['rate']);
        $this->assertFalse($rows['Awa']['admitted']);
    }

    public function test_attendance_threshold_admits_learners_at_or_above_it(): void
    {
        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 2);

        $admitted = SessionParticipant::whereNotNull('admitted_at')->pluck('formation_enrollment_id')->all();
        $this->assertEqualsCanonicalizing([$this->enrollments['awa']->id, $this->enrollments['jean']->id], $admitted);
    }

    public function test_the_session_trainer_chooses_the_admitted_learners(): void
    {
        $this->actingAs($this->trainerUser)
            ->putJson($this->url(), ['mode' => 'manual', 'admitted' => [$this->enrollments['lea']->id]])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 1);

        $this->assertNotNull(SessionParticipant::where('formation_enrollment_id', $this->enrollments['lea']->id)->value('admitted_at'));
    }

    public function test_criterion_preselection_can_be_adjusted_by_the_trainer(): void
    {
        // Critère 70 % : Awa (100 %) et Jean (75 %). Le formateur retire Jean et ajoute Léa (50 %).
        $this->actingAs($this->trainerUser)
            ->putJson($this->url(), [
                'mode' => 'manual',
                'threshold' => 70,
                'admitted' => [$this->enrollments['awa']->id, $this->enrollments['lea']->id],
            ])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 2);

        $modes = SessionParticipant::whereNotNull('admitted_at')->pluck('admission_mode', 'formation_enrollment_id');
        $this->assertSame('attendance', $modes[$this->enrollments['awa']->id]); // conforme au critère
        $this->assertSame('manual', $modes[$this->enrollments['lea']->id]);     // ajout du formateur
        $this->assertArrayNotHasKey($this->enrollments['jean']->id, $modes->all());
    }

    public function test_another_trainer_cannot_admit_in_a_session_he_does_not_run(): void
    {
        $other = User::factory()->create(['role_id' => Role::where('name', 'formateur')->value('id')]);
        Trainer::create(['user_id' => $other->id, 'first_name' => 'X', 'last_name' => 'Y', 'email' => $other->email, 'is_active' => true]);

        $this->actingAs($other)
            ->putJson($this->url(), ['mode' => 'manual', 'admitted' => [$this->enrollments['lea']->id]])
            ->assertForbidden();
    }

    public function test_a_certificate_cannot_be_issued_to_a_learner_who_is_not_admitted(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/certificates', ['enrollment_id' => $this->enrollments['lea']->id])
            ->assertStatus(422);

        $this->assertSame(0, Certificate::count());
    }

    public function test_certificates_are_issued_to_admitted_learners_only_with_a_three_year_validity(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');

        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])->assertOk();

        $this->actingAs($this->admin)->postJson($this->url('certificates'))
            ->assertOk()
            ->assertJsonPath('created', 2)
            ->assertJsonPath('summary.certified', 2);

        $certificate = Certificate::where('enrollment_id', $this->enrollments['awa']->id)->firstOrFail();
        $this->assertStringStartsWith('PEK-2026-', $certificate->number);
        $this->assertSame('2029-12-01', $certificate->expires_on->toDateString());
        $this->assertSame($this->session->id, $certificate->training_session_id);
        $this->assertEquals(100, $certificate->attendance_rate);
        $this->assertNull(Certificate::where('enrollment_id', $this->enrollments['lea']->id)->first());

        // Rejouer ne duplique rien.
        $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertJsonPath('created', 0);
        $this->assertSame(2, Certificate::count());

        Carbon::setTestNow();
    }

    public function test_the_certified_learner_is_notified_in_the_client_portal(): void
    {
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])->assertOk();
        $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertOk();
        $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertOk();

        $certificate = Certificate::where('enrollment_id', $this->enrollments['awa']->id)->firstOrFail();

        $response = $this->actingAsClient($this->learners['awa'])->getJson('/api/client/notifications')->assertOk();
        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'certificate_issued')
            ->assertJsonPath('data.0.entity_id', $certificate->id)
            ->assertJsonPath('unread_count', 1);
        $this->assertStringContainsString($certificate->number, $response->json('data.0.body'));
        $this->assertStringContainsString('Community Management', $response->json('data.0.body'));

        $this->actingAsClient($this->learners['lea'])->getJson('/api/client/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    private function actingAsClient(User $client): static
    {
        $client->withAccessToken($client->createToken('client-token')->accessToken);

        return $this->actingAs($client, 'sanctum');
    }

    public function test_a_certified_learner_stays_admitted_when_the_criterion_changes(): void
    {
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70]);
        $this->actingAs($this->admin)->postJson($this->url('certificates'));

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 90])
            ->assertOk()
            ->assertJsonPath('summary.admitted', 2); // Awa (100 %) + Jean (déjà certifié)
    }

    public function test_threshold_mode_is_refused_when_no_attendance_was_taken(): void
    {
        Attendance::query()->delete();

        $this->actingAs($this->admin)
            ->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])
            ->assertStatus(422);
    }

    public function test_public_search_by_name_and_expired_status(): void
    {
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70]);
        $this->actingAs($this->admin)->postJson($this->url('certificates'));
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/public/certificates/search?q=diop awa')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.learner', 'Awa Diop')
            ->assertJsonPath('data.0.course', 'Community Management')
            ->assertJsonPath('data.0.valid', true)
            ->assertJsonMissingPath('data.0.email');

        $this->getJson('/api/public/certificates/search?q=ab')->assertStatus(422);

        // Le QR code mène à la page de vérification du site client.
        config(['app.client_frontend_url' => 'https://client.example.test']);
        $number = Certificate::where('enrollment_id', $this->enrollments['awa']->id)->value('number');
        $verify = $this->getJson('/api/public/certificates/'.$number.'/verify')->assertOk();
        $this->assertSame('https://client.example.test/verifier-certificat/'.$number, $verify->json('verification_url'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $verify->json('qr'));

        $certificate = Certificate::where('enrollment_id', $this->enrollments['jean']->id)->firstOrFail();
        $certificate->update(['expires_on' => '2020-01-01']);

        $this->getJson('/api/public/certificates/'.$certificate->number.'/verify')
            ->assertOk()
            ->assertJsonPath('valid', false)
            ->assertJsonPath('validity_status', 'expired');
    }

    public function test_revoke_accepts_the_reason_sent_by_the_front(): void
    {
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70]);
        $this->actingAs($this->admin)->postJson($this->url('certificates'));
        $certificate = Certificate::firstOrFail();

        $this->actingAs($this->admin)
            ->postJson("/api/certificates/{$certificate->id}/revoke", ['revoked_reason' => 'Erreur de nom'])
            ->assertOk()
            ->assertJsonPath('status', 'revoked');
    }

    public function test_session_certificates_download_as_a_single_pdf(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD requis par dompdf pour les images PNG transparentes (logo).');
        }

        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70]);
        $this->actingAs($this->admin)->postJson($this->url('certificates'));

        $response = $this->actingAs($this->admin)->get($this->url('certificates/pdf'))->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    // ---------------------------------------------------------------- procédure 08/12

    public function test_a_learner_never_present_cannot_be_admitted(): void
    {
        // Retour du 08/12 : admise à 0 % de présence, certificat délivré.
        $zoe = User::factory()->create(['first_name' => 'Zoé', 'last_name' => 'Absente']);
        $enrollment = FormationEnrollment::create([
            'course_id' => $this->session->course_id, 'learner_user_id' => $zoe->id,
            'enrolled_at' => now(), 'status' => FormationEnrollment::STATUS_COMPLETED,
        ]);
        SessionParticipant::create(['training_session_id' => $this->session->id, 'formation_enrollment_id' => $enrollment->id, 'status' => 'enrolled']);

        $this->actingAs($this->trainerUser)
            ->putJson($this->url(), ['mode' => 'manual', 'admitted' => [$enrollment->id]])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => "Admission refusée :\nZoé Absente : Jamais présent (0 % de présence) : impossible d'admettre."]);

        $this->assertNull(SessionParticipant::where('formation_enrollment_id', $enrollment->id)->value('admitted_at'));
        $row = collect($this->actingAs($this->admin)->getJson($this->url())->json('participants'))->firstWhere('learner.first_name', 'Zoé');
        $this->assertNotEmpty($row['admission_blockers']);
    }

    public function test_nobody_can_be_admitted_when_no_seance_was_held(): void
    {
        $empty = TrainingSession::create([
            'course_id' => $this->session->course_id, 'agency_id' => $this->session->agency_id, 'trainer_id' => $this->session->trainer_id,
            'start_at' => '2026-09-01 09:00:00', 'end_at' => '2026-09-30 17:00:00',
        ]);
        SessionParticipant::create(['training_session_id' => $empty->id, 'formation_enrollment_id' => $this->enrollments['awa']->id, 'status' => 'enrolled']);

        $this->actingAs($this->admin)
            ->putJson("/api/training-sessions/{$empty->id}/admissions", ['mode' => 'manual', 'admitted' => [$this->enrollments['awa']->id]])
            ->assertStatus(422);
        $this->assertSame(0, SessionParticipant::where('training_session_id', $empty->id)->whereNotNull('admitted_at')->count());
    }

    public function test_no_certificate_until_the_training_is_completed(): void
    {
        $this->enrollments['awa']->update(['status' => FormationEnrollment::STATUS_ENROLLED]);
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])->assertOk();

        $res = $this->actingAs($this->admin)->postJson($this->url('certificates'))->assertOk()
            ->assertJsonPath('created', 1) // Jean seulement
            ->assertJsonPath('skipped.0.name', 'Awa Diop');
        $this->assertStringContainsString('pas encore terminée', $res->json('skipped.0.reasons.0'));
        $this->assertNull(Certificate::where('enrollment_id', $this->enrollments['awa']->id)->first());

        $this->actingAs($this->admin)
            ->postJson('/api/certificates', ['enrollment_id' => $this->enrollments['awa']->id])
            ->assertStatus(422);
    }

    public function test_no_certificate_until_the_training_is_fully_paid(): void
    {
        $invoice = \App\Models\Invoice::create([
            'number' => 'FAC-CERT-1', 'agency_id' => $this->session->agency_id, 'client_name' => 'Awa Diop',
            'invoice_date' => now()->toDateString(), 'payment_type' => 'cash',
            'total_amount' => 100000, 'amount_paid' => 40000, 'discount' => 0, 'vat_rate' => 0,
            'status' => 'partial', 'validation_status' => \App\Models\Invoice::VALIDATION_VALIDATED,
        ]);
        $this->enrollments['awa']->update(['invoice_id' => $invoice->id]);
        $this->actingAs($this->admin)->putJson($this->url(), ['mode' => 'attendance', 'threshold' => 70])->assertOk();

        $row = collect($this->actingAs($this->admin)->getJson($this->url())->json('participants'))->firstWhere('learner.first_name', 'Awa');
        $this->assertStringContainsString('non soldée', $row['certificate_blockers'][0]);

        $this->actingAs($this->admin)->postJson($this->url('certificates'), ['enrollment_ids' => [$this->enrollments['awa']->id]])
            ->assertOk()->assertJsonPath('created', 0);

        // Soldée : le certificat part.
        $invoice->update(['amount_paid' => 100000, 'status' => 'paid']);
        $this->actingAs($this->admin)->postJson($this->url('certificates'), ['enrollment_ids' => [$this->enrollments['awa']->id]])
            ->assertOk()->assertJsonPath('created', 1);
    }
}
