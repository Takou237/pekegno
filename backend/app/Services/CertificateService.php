<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Certificate;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Country;
use App\Models\FormationEnrollment;
use App\Models\SessionParticipant;
use App\Models\Setting;
use App\Models\TrainingSession;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Certificats de formation : présences d'une session, admission, délivrance,
 * QR code de vérification et PDF A4 paysage (un certificat par page).
 */
class CertificateService
{
    /** Statuts d'appel comptés comme présence (« late » : anciennes saisies). */
    public const PRESENT_STATUSES = [Attendance::STATUS_PRESENT, 'late'];

    /** @var array<string, list<array{exam: Exam, best: float|null, passed: bool}>> */
    private array $examResultsCache = [];

    /**
     * Présences de chaque apprenant sur la session : séances où il est présent,
     * nombre de séances tenues (appels distincts par date et module) et taux.
     * Le taux est null tant qu'aucun appel n'a été fait.
     *
     * @return array{seances: int, learners: array<string, array{present: int, rate: float|null}>}
     */
    public function attendanceStats(TrainingSession $session): array
    {
        $rows = Attendance::where('training_session_id', $session->id)
            ->get(['learner_user_id', 'course_module_id', 'session_date', 'status']);

        $seances = $rows
            ->map(fn (Attendance $a) => ($a->session_date?->toDateString() ?? '-').'|'.($a->course_module_id ?? '-'))
            ->unique()
            ->count();

        $learners = [];
        foreach ($rows->groupBy('learner_user_id') as $learnerId => $items) {
            $present = $items->filter(fn (Attendance $a) => in_array($a->status, self::PRESENT_STATUSES, true))
                ->map(fn (Attendance $a) => ($a->session_date?->toDateString() ?? '-').'|'.($a->course_module_id ?? '-'))
                ->unique()
                ->count();

            $learners[$learnerId] = [
                'present' => $present,
                'rate' => $seances > 0 ? round($present * 100 / $seances, 2) : null,
            ];
        }

        return ['seances' => $seances, 'learners' => $learners];
    }

    /**
     * Inscrits de la session (hors annulés), avec leur inscription et leur apprenant.
     *
     * @return Collection<int, SessionParticipant>
     */
    /**
     * Procédure (retour du 08/12) : on n'admet pas un apprenant qui n'a assisté
     * à aucune séance. Il faut au moins un appel dans la session et au moins
     * une présence de l'apprenant.
     *
     * @return list<string> raisons bloquantes (vide = admissible)
     */
    public function admissionBlockers(int $seances, ?float $rate): array
    {
        if ($seances === 0) {
            return ["Aucune séance n'a été tenue (aucun appel fait) : impossible d'admettre."];
        }
        if ($rate === null || $rate <= 0) {
            return ["Jamais présent (0 % de présence) : impossible d'admettre."];
        }

        return [];
    }

    /**
     * Réussite aux examens publiés de la formation de l'inscription : meilleur
     * score par examen (null si jamais tenté) et verdict global. Aucun examen
     * publié = critère ignoré (all_passed vrai).
     *
     * Examen facultatif (case décochée sur la formation) : les notes restent
     * affichées, mais all_passed est vrai et required faux.
     *
     * @return array{published: int, passed: int, best_scores: array<string, float|null>, all_passed: bool, required: bool}
     */
    public function examStatus(FormationEnrollment $enrollment): array
    {
        $results = $this->allExamResults($enrollment);
        $required = $this->examRequired($enrollment);
        $bestScores = [];
        $passed = 0;

        foreach ($results as $result) {
            $bestScores[$result['exam']->id] = $result['best'];
            if ($result['passed']) {
                $passed++;
            }
        }

        return [
            'published' => count($results),
            'passed' => $passed,
            'best_scores' => $bestScores,
            'all_passed' => ! $required || $passed === count($results),
            'required' => $required,
        ];
    }

    /**
     * @return list<string> raisons « Examen non réussi : {titre} » par examen manqué
     */
    public function examBlockers(FormationEnrollment $enrollment): array
    {
        $reasons = [];
        foreach ($this->examResults($enrollment) as $result) {
            if (! $result['passed']) {
                $reasons[] = 'Examen non réussi : '.$result['exam']->title;
            }
        }

        return $reasons;
    }

    /**
     * @return list<array{exam: Exam, best: float|null, passed: bool}>
     */
    private function examResults(FormationEnrollment $enrollment): array
    {
        // Case « examen obligatoire pour le certificat » décochée sur la
        // formation (réunion du 23/12) : ses examens ne bloquent ni
        // l'admission ni le certificat.
        return $this->examRequired($enrollment) ? $this->allExamResults($enrollment) : [];
    }

    private function examRequired(FormationEnrollment $enrollment): bool
    {
        $enrollment->loadMissing('course');

        return ! ($enrollment->course && $enrollment->course->exam_required_for_certificate === false);
    }

    /**
     * @return list<array{exam: Exam, best: float|null, passed: bool}>
     */
    private function allExamResults(FormationEnrollment $enrollment): array
    {
        $key = $enrollment->learner_user_id.'|'.$enrollment->course_id;
        if (array_key_exists($key, $this->examResultsCache)) {
            return $this->examResultsCache[$key];
        }

        $exams = Exam::where('course_id', $enrollment->course_id)
            ->where('status', Exam::STATUS_PUBLISHED)
            ->orderBy('title')
            ->get(['id', 'title', 'pass_score']);

        if ($exams->isEmpty()) {
            return $this->examResultsCache[$key] = [];
        }

        $attempts = ExamAttempt::where('learner_user_id', $enrollment->learner_user_id)
            ->whereIn('exam_id', $exams->pluck('id'))
            ->get(['exam_id', 'score']);

        $results = [];
        foreach ($exams as $exam) {
            $scores = $attempts->where('exam_id', $exam->id)
                ->pluck('score')
                ->filter(fn ($score) => $score !== null);
            $best = $scores->isEmpty() ? null : (float) $scores->max();

            $results[] = [
                'exam' => $exam,
                'best' => $best,
                'passed' => $best !== null && $best >= (float) $exam->pass_score,
            ];
        }

        return $this->examResultsCache[$key] = $results;
    }

    /**
     * Procédure de délivrance du certificat (retour du 08/12) : admis par le
     * formateur, formation soldée et parcours « formation terminée ».
     *
     * @return list<string> raisons bloquantes (vide = certificat délivrable)
     */
    public function certificateBlockers(FormationEnrollment $enrollment, bool $admitted): array
    {
        $enrollment->loadMissing('invoice');
        $reasons = [];

        if (! $admitted) {
            $reasons[] = "Non admis par le formateur.";
        }

        $reasons = array_merge($reasons, $this->examBlockers($enrollment));

        $invoice = $enrollment->invoice;
        if ($invoice) {
            if ($invoice->cancelled_at !== null) {
                $reasons[] = "Facture {$invoice->number} annulée.";
            } elseif ($invoice->validation_status !== \App\Models\Invoice::VALIDATION_VALIDATED) {
                $reasons[] = "Facture {$invoice->number} pas encore validée.";
            } elseif ($invoice->balance_due > 0) {
                $reasons[] = 'Formation non soldée : reste '.number_format($invoice->balance_due, 0, ',', ' ')." à payer (facture {$invoice->number}).";
            }
        }

        if ($enrollment->status !== FormationEnrollment::STATUS_COMPLETED) {
            $reasons[] = "Formation pas encore terminée (le parcours passe à « terminée » quand toutes ses sessions sont finies).";
        }

        return $reasons;
    }

    public function participants(TrainingSession $session): Collection
    {
        return SessionParticipant::where('training_session_id', $session->id)
            ->where('status', '!=', 'cancelled')
            ->with([
                'formationEnrollment.learner:id,first_name,last_name,email',
                'formationEnrollment.invoice:id,number,total_amount,amount_paid,status,validation_status,cancelled_at',
                'admittedBy:id,first_name,last_name',
            ])
            ->get()
            ->filter(fn (SessionParticipant $p) => $p->formationEnrollment !== null
                && $p->formationEnrollment->status !== FormationEnrollment::STATUS_CANCELLED
                && $p->formationEnrollment->status !== FormationEnrollment::STATUS_PENDING)
            ->sortBy(fn (SessionParticipant $p) => mb_strtolower(trim(
                ($p->formationEnrollment->learner?->last_name ?? '').' '.($p->formationEnrollment->learner?->first_name ?? '')
            )))
            ->values();
    }

    /**
     * Délivre le certificat d'une inscription admise. Renvoie le certificat
     * existant s'il y en a déjà un (une inscription = un certificat).
     */
    public function issue(FormationEnrollment $enrollment, ?TrainingSession $session, User $by, ?string $mention = null, ?float $attendanceRate = null): Certificate
    {
        $existing = Certificate::where('enrollment_id', $enrollment->id)->first();
        if ($existing) {
            return $existing;
        }

        $issuedOn = today();

        // Deux délivrances simultanées peuvent viser le même numéro : on réessaie.
        for ($attempt = 1; ; $attempt++) {
            try {
                $certificate = DB::transaction(fn () => Certificate::create([
                    'enrollment_id' => $enrollment->id,
                    'training_session_id' => $session?->id,
                    'number' => Certificate::generateNextNumber((int) $issuedOn->format('Y')),
                    'issued_on' => $issuedOn->toDateString(),
                    'expires_on' => $issuedOn->copy()->addYears(Certificate::VALIDITY_YEARS)->toDateString(),
                    'mention' => $mention,
                    'attendance_rate' => $attendanceRate,
                    'status' => Certificate::STATUS_ISSUED,
                    'created_by' => $by->id,
                ]));
                break;
            } catch (QueryException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }

        $this->notifyLearner($enrollment, $certificate);

        return $certificate;
    }

    /** Notification du portail client : l'apprenant voit son certificat délivré. */
    private function notifyLearner(FormationEnrollment $enrollment, Certificate $certificate): void
    {
        if (! $enrollment->learner_user_id) {
            return;
        }

        $courseName = $enrollment->course?->name ?? 'votre formation';

        app(AgencyNotifier::class)->notify(
            $enrollment->learner_user_id,
            'certificate_issued',
            'Votre certificat est délivré',
            "Certificat {$certificate->number} pour la formation « {$courseName} », valable jusqu'au {$certificate->expires_on->format('d/m/Y')}.",
            'certificate',
            $certificate->id,
            ['number' => $certificate->number],
            'certificate_issued:'.$certificate->id,
        );
    }

    /** Adresse publique de vérification (cible du QR code). */
    public function verificationUrl(Certificate $certificate): string
    {
        // Page publique du site client (le QR mène à l'espace de vérification).
        $base = rtrim((string) (config('app.client_frontend_url') ?: config('app.frontend_url')), '/');

        return $base.'/verifier-certificat/'.rawurlencode($certificate->number);
    }

    /** QR code SVG (data URI) pointant vers la page publique de vérification. */
    public function qrDataUri(string $content): string
    {
        $renderer = new ImageRenderer(new RendererStyle(300, 1), new SvgImageBackEnd);
        $svg = (new Writer($renderer))->writeString($content);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * Identité imprimée sur un certificat (retour du 08/12) : chaque pays a la
     * sienne — cachet, signature, RCCM, nom et titre du signataire (Pays →
     * Modèle de facture). Un champ vide dans le pays reprend celui de PEKEGNO
     * Group (Réglages → Signature & cachet).
     *
     * @return array{rccm: string, signatory_name: string, signatory_title: string, signature_path: string|null, stamp_path: string|null}
     */
    public function branding(?Country $country = null): array
    {
        $c = $country?->invoice_settings ?? [];
        $pick = function (string $countryKey, string $groupKey) use ($c): ?string {
            $value = $c[$countryKey] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            $group = Setting::get($groupKey);

            return is_string($group) && trim($group) !== '' ? trim($group) : null;
        };

        return [
            'rccm' => (string) ($pick('rccm', 'group_rccm') ?? ''),
            'signatory_name' => (string) ($pick('certificate_signatory_name', 'certificate_signatory_name') ?? ''),
            'signatory_title' => (string) ($pick('certificate_signatory_title', 'certificate_signatory_title') ?? 'Directeur de certification'),
            'signature_path' => $this->localPublicPath($pick('signature_url', 'group_signature_url')),
            'stamp_path' => $this->localPublicPath($pick('stamp_url', 'group_stamp_url')),
        ];
    }

    /** Pays du certificat : celui de l'agence de la session, sinon de la facture d'inscription. */
    public function countryOf(Certificate $certificate): ?Country
    {
        $certificate->loadMissing(['session.agency.geoCountry', 'enrollment.invoice.agency.geoCountry']);

        return $certificate->session?->agency?->geoCountry
            ?? $certificate->enrollment?->invoice?->agency?->geoCountry;
    }

    /**
     * Données d'affichage d'un certificat (nom, formation, période, dates, QR).
     *
     * @return array<string, mixed>
     */
    public function viewData(Certificate $certificate): array
    {
        $certificate->loadMissing([
            'enrollment.learner:id,first_name,last_name',
            'enrollment.course:id,name',
            'session:id,course_id,agency_id,start_at,end_at',
        ]);

        $learner = $certificate->enrollment?->learner;
        [$from, $to] = $this->period($certificate);

        $name = mb_strtoupper(trim(($learner?->last_name ?? '').' '.($learner?->first_name ?? '')));
        $course = mb_strtoupper((string) ($certificate->enrollment?->course?->name ?? ''));

        return [
            'certificate' => $certificate,
            'name' => $name,
            'course' => $course,
            // Une seule ligne sur la page : police réduite pour les textes longs.
            'name_size' => $this->fitSize(mb_strlen($name), [30 => 21, 40 => 17, 55 => 13], 11),
            'course_size' => $this->fitSize(mb_strlen($course), [32 => 18, 44 => 14, 58 => 11], 9),
            'from' => $from ? $this->longDate($from) : null,
            'to' => $to ? $this->longDate($to) : null,
            'issued_on' => $certificate->issued_on?->format('d/m/Y'),
            'expires_on' => ($certificate->expires_on ?? $certificate->issued_on?->copy()->addYears(Certificate::VALIDITY_YEARS))?->format('d/m/Y'),
            'qr' => $this->qrDataUri($this->verificationUrl($certificate)),
            'verification_url' => $this->verificationUrl($certificate),
            'revoked' => $certificate->status === Certificate::STATUS_REVOKED,
            // Identité du pays du certificat (une page par certificat, pays possiblement différents).
            'branding' => $this->branding($this->countryOf($certificate)),
        ];
    }

    /**
     * PDF A4 paysage, un certificat par page.
     *
     * @param  iterable<Certificate>  $certificates
     */
    public function pdf(iterable $certificates): \Barryvdh\DomPDF\PDF
    {
        // Cache des polices de dompdf (créé au premier rendu).
        File::ensureDirectoryExists(storage_path('fonts'));

        $pages = collect($certificates)->map(fn (Certificate $c) => $this->viewData($c))->values();

        return Pdf::loadView('pdf.certificate', [
            'pages' => $pages,
            'assets' => [
                'background' => resource_path('certificates/background.jpg'),
                'logo' => resource_path('certificates/logo.png'),
                'fonts' => resource_path('fonts'),
            ],
        ])->setPaper('a4', 'landscape');
    }

    /**
     * Période de formation : dates de la session suivie ; sans session connue,
     * la première et la dernière session de l'inscription.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    private function period(Certificate $certificate): array
    {
        $session = $certificate->session;

        if (! $session && $certificate->enrollment) {
            $sessions = TrainingSession::whereIn('id', SessionParticipant::where('formation_enrollment_id', $certificate->enrollment->id)
                ->select('training_session_id'))
                ->get(['id', 'start_at', 'end_at']);
            $from = $sessions->min('start_at');
            $to = $sessions->max('end_at');

            return [$from ? Carbon::parse($from) : null, $to ? Carbon::parse($to) : ($from ? $certificate->issued_on : null)];
        }

        if (! $session) {
            return [null, null];
        }

        // Session illimitée (sans date de fin) : jusqu'à la délivrance.
        return [$session->start_at, $session->end_at ?? $certificate->issued_on];
    }

    /** @param  array<int, int>  $steps  longueur max => taille (pt) */
    private function fitSize(int $length, array $steps, int $min): int
    {
        foreach ($steps as $max => $size) {
            if ($length <= $max) {
                return $size;
            }
        }

        return $min;
    }

    private function longDate(Carbon $date): string
    {
        $months = ['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

        return $date->format('d').' '.$months[(int) $date->format('n') - 1].' '.$date->format('Y');
    }

    /** Chemin local d'un fichier du disque public à partir de son URL (…/storage/…). */
    private function localPublicPath(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $pos = strpos($url, '/storage/');
        $relative = $pos !== false ? substr($url, $pos + strlen('/storage/')) : ltrim($url, '/');
        $relative = rawurldecode(strtok($relative, '?') ?: '');

        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }

        $path = Storage::disk('public')->path($relative);

        return is_file($path) ? $path : null;
    }
}
