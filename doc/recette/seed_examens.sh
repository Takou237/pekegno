#!/usr/bin/env bash
# Ajoute le jeu de données « Formation Démo — Examens en ligne » à la base de recette :
# formation, session terminée, 2 apprenantes (Jeanne Mvondo + Amina Ngo), présences 100 %
# et factures soldées. À lancer APRÈS `doc/recette/local.sh reset`.
#   doc/recette/seed_examens.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BACKEND="$ROOT/backend"
PG=pekegno-recette-pg
IMAGE=pekegno-php-gd-test
DB_PORT=5440

if ! docker ps -a --format '{{.Names}}' | grep -qx "$PG"; then
  echo "Base de recette absente : lancez d'abord doc/recette/local.sh reset" >&2
  exit 1
fi
docker start "$PG" >/dev/null 2>&1 || true
for _ in $(seq 1 30); do docker exec "$PG" pg_isready -U pekegno >/dev/null 2>&1 && break; sleep 1; done

docker run --rm -i --network=host -v "$BACKEND":/app -w /app \
  -e DB_CONNECTION=pgsql -e DB_HOST=127.0.0.1 -e DB_PORT="$DB_PORT" \
  -e DB_DATABASE=pekegno_recette -e DB_USERNAME=pekegno -e DB_PASSWORD=secret \
  -e APP_ENV=local -e APP_URL=http://localhost:8010 \
  -e FRONTEND_URL=http://localhost:5175 -e CLIENT_FRONTEND_URL=http://localhost:5176 \
  -e CLIENT_EMAILS_ENABLED=false -e API_RESPONSE_CACHE=false \
  "$IMAGE" php <<'PHP'
<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Models\Agency;
use App\Models\Attendance;
use App\Models\Course;
use App\Models\Department;
use App\Models\FormationEnrollment;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\TrainingSession;
use App\Models\Trainer;
use App\Models\User;

$existing = Course::where('code', 'DEMO-EXAM-001')->first();
if ($existing) {
    $session = TrainingSession::where('course_id', $existing->id)->first();
    echo "Données déjà présentes : {$existing->name}\n";
    echo "Formation : {$existing->id}\n";
    echo "Session : ".($session?->id ?? '—')."\n";
    exit(0);
}

$result = DB::transaction(function () {
    $agency = Agency::where('name', 'Agence Principale Douala')->firstOrFail();
    $academy = Department::where('name', 'Academy Douala')->firstOrFail();
    $roleClient = Role::where('name', 'client')->firstOrFail();
    $admin = User::where('email', 'michaelkengne7@gmail.com')->firstOrFail();
    $seller = User::where('email', 'kengnem070+v1@gmail.com')->firstOrFail();
    $trainer = Trainer::where('email', 'mikeyken848+f1@gmail.com')->firstOrFail();
    $jeanne = User::where('email', 'michaelkengne7+cl@gmail.com')->firstOrFail();

    $amina = User::where('email', 'michaelkengne7+cl2@gmail.com')->first();
    if (! $amina) {
        $amina = User::create([
            'username' => 'amina.ngo',
            'email' => 'michaelkengne7+cl2@gmail.com',
            'password' => Hash::make('Pekegno@2026'),
            'first_name' => 'Amina',
            'last_name' => 'Ngo',
            'phone' => '+237 690 00 00 02',
            'country_id' => $jeanne->country_id,
            'country' => 'Cameroun',
            'city' => 'Douala',
            'role_id' => $roleClient->id,
            'registered_agency_id' => $agency->id,
            'status' => 'active',
            'is_active' => true,
            'is_password_change_required' => false,
            'email_verified_at' => now(),
            'two_factor_enabled' => false,
            'two_factor_channel' => 'email',
            'registered_at' => now(),
        ]);
        $amina->assignClientNumber();
    }

    $course = Course::create([
        'code' => 'DEMO-EXAM-001',
        'name' => 'Formation Démo — Examens en ligne',
        'slug' => 'formation-demo-examens-en-ligne',
        'description' => "Parcours de démonstration pour la recette de l'espace apprenant : validation de session, retours formateur, examen QCM en ligne et admission.",
        'objective' => "Tester de bout en bout le parcours apprenant et le critère de réussite aux examens.",
        'mode' => 'in_person',
        'price' => 50000,
        'duration_hours' => 14,
        'duration_type' => 'limited',
        'agency_id' => $agency->id,
        'is_active' => true,
        'is_public' => true,
    ]);

    $session = TrainingSession::create([
        'course_id' => $course->id,
        'trainer_id' => $trainer->id,
        'agency_id' => $agency->id,
        'start_at' => now()->subDays(4)->setTime(9, 0),
        'end_at' => now()->subDay()->setTime(17, 0),
        'max_capacity' => 10,
        'price' => 50000,
        'duration_type' => 'unlimited',
        'status' => TrainingSession::STATUS_COMPLETED,
    ]);

    $learners = [
        [$jeanne, 'FAC-DEMO-001'],
        [$amina, 'FAC-DEMO-002'],
    ];
    foreach ($learners as [$learner, $invoiceNumber]) {
        $fullName = trim($learner->first_name.' '.$learner->last_name);
        $invoice = Invoice::create([
            'number' => $invoiceNumber,
            'agency_id' => $agency->id,
            'client_id' => $learner->id,
            'client_name' => $fullName,
            'seller_user_id' => $seller->id,
            'created_by' => $admin->id,
            'invoice_date' => now()->subDays(5),
            'payment_type' => 'cash',
            'total_amount' => 50000,
            'amount_paid' => 50000,
            'status' => 'paid',
            'validation_status' => Invoice::VALIDATION_VALIDATED,
            'validated_by' => $admin->id,
            'validated_at' => now()->subDays(5),
            'source' => 'in_person',
            'comment' => 'Facture de démonstration — Formation Démo Examens',
        ]);

        $enrollment = FormationEnrollment::create([
            'course_id' => $course->id,
            'learner_user_id' => $learner->id,
            'invoice_id' => $invoice->id,
            'requested_session_id' => $session->id,
            'seller_user_id' => $seller->id,
            'enrolled_at' => now()->subDays(5),
            'status' => FormationEnrollment::STATUS_COMPLETED,
            'notes' => 'Inscription de démonstration pour la recette examens.',
        ]);

        SessionParticipant::create([
            'training_session_id' => $session->id,
            'formation_enrollment_id' => $enrollment->id,
            'status' => 'enrolled',
            'attendance_rate' => 100,
        ]);

        foreach ([0, 2] as $offset) {
            Attendance::create([
                'training_session_id' => $session->id,
                'learner_user_id' => $learner->id,
                'course_module_id' => null,
                'session_date' => $session->start_at->copy()->addDays($offset)->toDateString(),
                'status' => Attendance::STATUS_PRESENT,
                'recorded_by' => $trainer->user_id,
                'recorded_at' => $session->start_at->copy()->addDays($offset)->setTime(12, 0),
            ]);
        }
    }

    return [
        'academy_id' => $academy->id,
        'course_id' => $course->id,
        'course_name' => $course->name,
        'session_id' => $session->id,
        'amina_email' => $amina->email,
        'session_start' => $session->start_at->toDateTimeString(),
        'session_end' => $session->end_at->toDateTimeString(),
    ];
});

echo "Jeu de données examens créé.\n";
foreach ($result as $key => $value) {
    echo str_pad($key, 16).": {$value}\n";
}
PHP
