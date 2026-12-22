<?php

namespace App\Http\Controllers\Api;

use App\Models\Commercial;
use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\FormationEnrollmentActivator;
use App\Services\InvoiceNumberGenerator;
use App\Services\PaymentService;
use App\Services\PendingInvoiceNotifier;
use App\Services\SaleAgencyResolver;
use App\Services\SellerProfileService;
use App\Support\InvoiceValidators;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FormationEnrollmentController extends Controller
{
    public function __construct(
        private readonly InvoiceNumberGenerator $invoiceNumber,
        private readonly ActivityLogger $logger,
        private readonly SellerProfileService $sellerProfiles,
        private readonly PaymentService $paymentService,
        private readonly PendingInvoiceNotifier $pendingNotifier,
        private readonly SaleAgencyResolver $agencyResolver,
        private readonly FormationEnrollmentActivator $activator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = FormationEnrollment::with(['course' => fn ($q) => $q->withCount('sessions', 'modules'), 'learner', 'invoice', 'seller', 'sellerTrainer']);

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->input('course_id'));
        }

        if ($request->filled('learner_user_id')) {
            $query->where('learner_user_id', $request->input('learner_user_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        } else {
            // Par défaut on masque les inscriptions annulées : une inscription
            // supprimée (annulée) ne « réapparaît » pas dans la liste active.
            $query->whereNot('status', 'cancelled');
        }

        if ($request->filled('agency_id')) {
            $query->whereHas('course', fn ($q) => $q->where('agency_id', $request->input('agency_id')));
        }

        $enrollments = $query->orderByDesc('enrolled_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json($enrollments);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => 'required|exists:courses,id',
            'learner_user_id' => 'required|exists:users,id',
            'invoice_id' => 'nullable|exists:invoices,id',
            'seller_user_id' => 'nullable|exists:users,id',
            'seller_trainer_id' => 'nullable|exists:trainers,id|prohibits:seller_user_id',
            'training_session_id' => 'nullable|exists:training_sessions,id',
            'amount_paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            // P9 : mode de paiement obligatoire dès qu'un montant est encaissé.
            'payment_type' => [\Illuminate\Validation\Rule::requiredIf(fn () => (float) $request->input('amount_paid', 0) > 0), 'nullable', 'string', \App\Support\PaymentMethods::rule()],
            // P11 : numéro de transaction obligatoire en mobile money dès qu'un montant est encaissé.
            'transaction_reference' => \App\Support\TransactionReference::rules(fn () => $request->input('payment_type'), fn () => (float) $request->input('amount_paid', 0) > 0),
            'discount_type' => 'nullable|required_with:discount_value|in:amount,percent',
            'discount_value' => 'nullable|required_with:discount_type|numeric|min:0',
            'proof_file' => ['nullable', 'file', 'image', 'mimes:jpeg,png,gif,webp', 'max:5120'],
            'client_was_created' => 'sometimes|boolean',
        ]);

        if (! User::whereKey($validated['learner_user_id'])->whereHas('role', fn ($q) => $q->where('name', 'client'))->exists()) {
            return response()->json([
                'message' => 'Le bénéficiaire doit être un apprenant (client).',
                'errors' => ['learner_user_id' => ['Sélectionnez un apprenant valide.']],
            ], 422);
        }

        $existing = FormationEnrollment::where('course_id', $validated['course_id'])
            ->where('learner_user_id', $validated['learner_user_id'])
            ->first();

        if ($existing && $existing->status !== 'cancelled') {
            return response()->json(['message' => $existing->status === FormationEnrollment::STATUS_PENDING
                ? 'L\'apprenant a déjà une inscription à cette formation en attente de validation de facture.'
                : 'L\'apprenant est déjà inscrit à cette formation.'], 409);
        }

        $requestedSessionId = $validated['training_session_id'] ?? null;

        if ($requestedSessionId) {
            $session = TrainingSession::find($requestedSessionId);

            if (! $session || $session->course_id !== $validated['course_id']) {
                return response()->json([
                    'message' => 'La session sélectionnée n\'appartient pas à cette formation.',
                    'errors' => ['training_session_id' => ['Session invalide pour cette formation.']],
                ], 422);
            }

            $participantCount = SessionParticipant::where('training_session_id', $session->id)
                ->where('status', 'enrolled')
                ->count();

            if ($session->max_capacity !== null && $participantCount >= $session->max_capacity) {
                return response()->json([
                    'message' => 'Cette session est complète, la capacité maximale est atteinte.',
                    'errors' => ['training_session_id' => ['Session complète.']],
                ], 422);
            }
        }

        // La remise est libre (pourcentage ou montant fixe) et accessible à tout
        // rôle disposant d'enrollments.creer : elle est plafonnée au prix de la
        // formation pour que la facture ne devienne jamais négative.
        $discountAmount = $this->resolveDiscountAmount($validated);

        $validated['enrolled_at'] = now();

        // T8 : sans vendeur explicite, c'est l'utilisateur connecté (commercial, caissier…)
        // qui est crédité de la vente, sur l'inscription comme sur la facture générée.
        if (empty($validated['seller_user_id']) && empty($validated['seller_trainer_id'])) {
            $validated['seller_user_id'] = $request->user()?->id;
        }

        $invoiceProvided = ! empty($validated['invoice_id']);

        $enrollment = DB::transaction(function () use ($validated, $request, $existing, $requestedSessionId, $discountAmount, $invoiceProvided) {
            $invoiceId = $validated['invoice_id'] ?? null;

            if (! $invoiceId) {
                $invoiceId = $this->generateInvoiceForEnrollment($validated, $request, $discountAmount) ?? null;
                $validated['invoice_id'] = $invoiceId;
            }

            // Facture en attente de validation : l'apprenant n'est pas encore inscrit
            // (statut pending, aucune place en session). La session choisie est
            // mémorisée et lui sera attribuée à la validation de la facture.
            $invoice = $invoiceId ? Invoice::find($invoiceId) : null;
            $status = $this->activator->initialStatusFor($invoice);
            $isPending = $status === FormationEnrollment::STATUS_PENDING;
            $validated['status'] = $status;
            $validated['requested_session_id'] = $isPending ? $requestedSessionId : null;

            if ($existing) {
                $existing->update([
                    'status' => $status,
                    'requested_session_id' => $validated['requested_session_id'],
                    'enrolled_at' => $validated['enrolled_at'],
                    'invoice_id' => $invoiceId ?? $existing->invoice_id,
                    'notes' => $validated['notes'] ?? $existing->notes,
                    'discount_type' => $validated['discount_type'] ?? null,
                    'discount_value' => $validated['discount_value'] ?? null,
                ]);

                $enrollment = $existing;
            } else {
                $enrollment = FormationEnrollment::create($validated);
            }

            if (! $isPending) {
                $this->activator->assignToAvailableSessions($enrollment, $requestedSessionId);
            }

            // L'avance est encaissée une fois l'inscription créée : la résolution
            // du vendeur (notamment formateur sans compte) s'appuie sur le lien
            // formation_enrollments.invoice_id pour générer la commission.
            $amountPaid = $invoice
                ? min((float) ($validated['amount_paid'] ?? 0), (float) $invoice->total_amount)
                : 0.0;
            $needsValidation = InvoiceValidators::sellerNeedsValidation($request->user()->role?->name);

            if (! $invoiceProvided && $invoice && ! $needsValidation && $amountPaid > 0) {
                $this->paymentService->applyPayment(
                    $invoice,
                    $amountPaid,
                    $validated['payment_type'] ?? 'cash',
                    $amountPaid < (float) $invoice->total_amount,
                    $request->user()->id,
                    reference: $validated['transaction_reference'] ?? null,
                );
            }

            $enrollment->load(['course', 'learner', 'invoice', 'seller', 'sellerTrainer']);

            return $enrollment;
        });

        // Inscription saisie par un commercial : la facture générée attend la
        // validation d'un caissier, prévenu par email (hors transaction).
        if (! $invoiceProvided && $enrollment->invoice?->validation_status === Invoice::VALIDATION_PENDING) {
            $this->pendingNotifier->notify($enrollment->invoice);
        }

        return response()->json($enrollment, 201);
    }

    public function show(FormationEnrollment $formationEnrollment): JsonResponse
    {
        $formationEnrollment->load(['course.modules', 'learner', 'invoice', 'seller', 'sellerTrainer']);

        return response()->json($formationEnrollment);
    }

    public function update(Request $request, FormationEnrollment $formationEnrollment): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:pending,enrolled,completed,cancelled',
            'notes' => 'nullable|string',
            'invoice_id' => 'nullable|exists:invoices,id',
            'seller_user_id' => 'nullable|exists:users,id',
            'seller_trainer_id' => 'nullable|exists:trainers,id|prohibits:seller_user_id',
        ]);

        $previousStatus = $formationEnrollment->status;

        // Une inscription en attente ne devient effective qu'à la validation de sa
        // facture : on ne peut que l'annuler à la main, pas forcer l'inscription.
        if ($previousStatus === FormationEnrollment::STATUS_PENDING
            && array_key_exists('status', $validated)
            && ! in_array($validated['status'], [FormationEnrollment::STATUS_PENDING, FormationEnrollment::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'status' => 'Cette inscription attend la validation de sa facture : elle ne peut qu\'être annulée.',
            ]);
        }

        // Le statut « en attente » est réservé au circuit de validation de facture.
        if ($previousStatus !== FormationEnrollment::STATUS_PENDING
            && ($validated['status'] ?? null) === FormationEnrollment::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => 'Une inscription ne peut pas être remise en attente de validation.',
            ]);
        }

        if (($validated['status'] ?? null) === FormationEnrollment::STATUS_CANCELLED) {
            $validated['requested_session_id'] = null;
        }

        $formationEnrollment->update($validated);

        if (array_key_exists('status', $validated) && $validated['status'] !== $previousStatus) {
            if ($validated['status'] === 'cancelled') {
                // On annule les participations pas encore terminées : le passé reste historisé.
                SessionParticipant::where('formation_enrollment_id', $formationEnrollment->id)
                    ->whereHas('session', fn ($q) => $q->where(fn ($w) => $w->where('end_at', '>', now())->orWhereNull('end_at')))
                    ->update(['status' => 'cancelled']);
            } else {
                // Réactivation : on resynchronise aussi les sessions créées pendant l'annulation.
                $this->activator->assignToAvailableSessions($formationEnrollment);
            }
        }

        $formationEnrollment->load(['course', 'learner', 'seller', 'sellerTrainer']);

        return response()->json($formationEnrollment);
    }

    /**
     * « Supprimer » = annuler (jamais de suppression physique) pour préserver l'historique.
     * La facture liée à l'inscription est également annulée.
     */
    public function destroy(FormationEnrollment $formationEnrollment): JsonResponse
    {
        DB::transaction(function () use ($formationEnrollment) {
            $formationEnrollment->update(['status' => 'cancelled']);
            SessionParticipant::where('formation_enrollment_id', $formationEnrollment->id)
                ->whereHas('session', fn ($q) => $q->where(fn ($w) => $w->where('end_at', '>', now())->orWhereNull('end_at')))
                ->update(['status' => 'cancelled']);

            if ($formationEnrollment->invoice_id) {
                $invoice = Invoice::find($formationEnrollment->invoice_id);
                if ($invoice && $invoice->cancelled_at === null) {
                    $invoice->update(['cancelled_at' => now()]);
                    $invoice->refreshStatus();
                    $invoice->save();
                    // Paiements, recettes comptables et commissions annulés avec la facture.
                    app(\App\Services\InvoiceCancellationService::class)->reverseFinancials($invoice, auth()->id());

                    // B8 : la facture quittait la liste sans aucune trace au journal.
                    $this->logger->log(
                        'cancelled',
                        'invoice',
                        $invoice->id,
                        "Facture {$invoice->number} annulée avec la suppression de l'inscription",
                        agencyId: $invoice->agency_id,
                    );
                }
            }
        });

        return response()->json(null, 204);
    }

    /**
     * Liste des apprenants d'une formation avec leur progression.
     */
    public function learners(Request $request, Course $course): JsonResponse
    {
        $enrollments = FormationEnrollment::where('course_id', $course->id)
            ->with(['learner', 'seller', 'sellerTrainer'])
            ->get()
            ->map(fn (FormationEnrollment $e) => [
                'id' => $e->id,
                'learner' => $e->learner,
                'status' => $e->status,
                'enrolled_at' => $e->enrolled_at,
                'seller' => $e->seller,
                'seller_trainer' => $e->sellerTrainer,
                'notes' => $e->notes,
            ]);

        return response()->json($enrollments);
    }

    /**
     * Résout la remise saisie sur l'inscription en montant (pas en pourcentage).
     *
     * La remise est plafonnée au prix de la formation : au-delà, la facture
     * deviendrait négative. Une remise de 100 % est admise (inscription offerte),
     * elle produit une facture à 0 avec la ligne conservée au prix catalogue.
     */
    private function resolveDiscountAmount(array $validated): float
    {
        $type = $validated['discount_type'] ?? null;
        $value = $validated['discount_value'] ?? null;

        if ($type === null || $value === null) {
            return 0.0;
        }

        $value = (float) $value;
        $price = (float) (Course::find($validated['course_id'])?->effective_price);

        if ($type === FormationEnrollment::DISCOUNT_TYPE_PERCENT) {
            if ($value <= 0 || $value > 100) {
                throw ValidationException::withMessages([
                    'discount_value' => 'Le pourcentage de remise doit être compris entre 0 et 100.',
                ]);
            }

            return round($price * ($value / 100), 2);
        }

        if ($value > $price) {
            throw ValidationException::withMessages([
                'discount_value' => 'La remise ne peut pas dépasser le prix de la formation.',
            ]);
        }

        return round($value, 2);
    }

    /**
     * Génère automatiquement la facture d'inscription à partir du prix de la formation
     * (et du commercial/employé vendeur sélectionné, le cas échéant).
     *
     * La remise éventuelle est appliquée comme sur une facture saisie au guichet :
     * la ligne garde le prix catalogue, `discount` porte la remise en montant et
     * `total_amount` le montant net réellement dû. Attention : si l'appelant
     * fournit lui-même `invoice_id`, aucune facture n'est générée et la remise
     * reste uniquement tracée sur l'inscription.
     *
     * Créée par un commercial : la facture naît en attente de validation (validation_status
     * = pending, hors comptabilité) et le montant annoncé comme payé est conservé comme
     * avance déclarée (declared_advance) — le commercial ne peut pas manier la caisse.
     * C'est le caissier / la direction qui valide, applique l'avance et encaisse le reste.
     * Créée par un autre rôle (guichet) : la facture est directement validée.
     */
    private function generateInvoiceForEnrollment(array $validated, Request $request, float $discountAmount = 0.0): ?string
    {
        $course = Course::find($validated['course_id']);

        if (! $course) {
            return null;
        }

        $price = (float) $course->effective_price;

        if ($price <= 0) {
            return null;
        }

        $total = round(max(0, $price - $discountAmount), 2);

        if ($total > 0 && (float) ($validated['amount_paid'] ?? 0) <= 0) {
            throw ValidationException::withMessages([
                'amount_paid' => "L'avance est obligatoire.",
            ]);
        }

        // Le plafond d'encaissement suit le montant net : payer le prix catalogue
        // alors qu'une remise a été accordée ferait un trop-perçu sur la facture.
        $amountPaid = min((float) ($validated['amount_paid'] ?? 0), $total);

        $learner = User::find($validated['learner_user_id']);

        $sellerUserId = $validated['seller_user_id'] ?? null;

        if ($sellerUserId === null && empty($validated['seller_trainer_id'])) {
            $sellerUserId = $request->user()?->id;
        }

        $commercialId = null;

        // Vendeur commercial / community-manager sans fiche vendeur : on la crée
        // pour que l'inscription remonte dans ses factures, stats et rapport.
        if (! empty($sellerUserId) && ($sellerUser = User::find($sellerUserId))?->actsAsCommercial()) {
            app(\App\Services\CommercialProfileService::class)->ensureFor($sellerUser);
        }

        if (! empty($sellerUserId)) {
            $commercial = Commercial::where('user_id', $sellerUserId)
                ->where('is_active', true)
                ->first();

            if ($commercial) {
                $commercialId = $commercial->id;
            }
        }

        $sellerTrainerName = null;

        if (! empty($validated['seller_trainer_id'])) {
            $sellerTrainer = Trainer::find($validated['seller_trainer_id']);
            $sellerTrainerName = $sellerTrainer
                ? trim(implode(' ', array_filter([$sellerTrainer->first_name, $sellerTrainer->last_name]))) ?: null
                : null;
        }

        // Une formation globale n'a pas d'agence : la vente est alors rattachée à
        // l'agence du vendeur, sinon elle échappe au bilan du jour et à la caisse.
        $agencyId = $this->agencyResolver->resolve(
            $course->agency_id,
            $request->user(),
            $commercialId,
            $sellerUserId,
            $validated['seller_trainer_id'] ?? null,
        );

        // Vendeur formateur → son profil vendeur est garanti (taux non inventé).
        if ($sellerUserId !== null) {
            $sellerUser = User::find($sellerUserId);
            if ($sellerUser) {
                $this->sellerProfiles->ensureForUser($sellerUser, $agencyId);
            }
        } elseif (! empty($validated['seller_trainer_id']) && isset($sellerTrainer) && $sellerTrainer->user_id) {
            $this->sellerProfiles->ensureForTrainer($sellerTrainer, $agencyId);
        }

        $comment = "Inscription à la formation {$course->name}";

        if ($sellerTrainerName) {
            $comment .= " — Vendeur : {$sellerTrainerName}";
        }

        if ($discountAmount > 0) {
            $comment .= ' — Remise : '.number_format($discountAmount, 0, ',', ' ');
        }

        // Un commercial ou un chef d'agence / de département n'encaisse pas : le montant saisi comme « payé » devient
        // une avance déclarée, appliquée à la validation par le caissier, et la facture
        // part en attente de validation au lieu d'entrer directement en comptabilité.
        $needsValidation = InvoiceValidators::sellerNeedsValidation($request->user()->role?->name);

        $invoice = Invoice::create([
            'number' => $this->invoiceNumber->next(),
            'agency_id' => $agencyId,
            'client_id' => $validated['learner_user_id'],
            'created_by' => $request->user()->id,
            'client_name' => $learner ? trim("{$learner->first_name} {$learner->last_name}") : null,
            'client_was_created' => $request->boolean('client_was_created'),
            'commercial_id' => $commercialId,
            'seller_user_id' => $sellerUserId,
            'invoice_date' => now(),
            'payment_type' => $validated['payment_type'] ?? null,
            'total_amount' => $total,
            // Le montant versé est encaissé plus bas via PaymentService (ligne de
            // paiement, caisse, comptabilité, commission) : écrire amount_paid
            // directement laissait l'argent hors du bilan et de la trésorerie.
            'amount_paid' => 0,
            'declared_advance' => $needsValidation && $amountPaid > 0 ? $amountPaid : null,
            'discount' => $discountAmount,
            'vat_rate' => 0,
            'status' => 'unpaid',
            'validation_status' => $needsValidation ? Invoice::VALIDATION_PENDING : Invoice::VALIDATION_VALIDATED,
            'comment' => $comment,
        ]);

        $invoice->refreshStatus();
        $invoice->save();

        $invoice->items()->create([
            'service_id' => null,
            'label' => (str_starts_with(mb_strtolower($course->name), 'formation') ? $course->name : "Formation {$course->name}")." ({$course->code})",
            'unit_price' => $price,
            'quantity' => 1,
            'line_total' => $price,
        ]);

        // Preuve de paiement jointe à l'inscription : si le commercial en fournit une
        // dès la création, elle est rattachée à la facture (examinée par le caissier
        // avant validation). Elle reste optionnelle ici : le commercial peut aussi
        // la téléverser ensuite sur la facture en attente.
        if ($request->hasFile('proof_file')) {
            $path = $request->file('proof_file')->store('payment-proofs', 'public');

            PaymentProof::create([
                'invoice_id' => $invoice->id,
                'submitted_by' => $request->user()->id,
                'payment_method' => $validated['payment_type'] ?? 'cash',
                'reference' => $validated['transaction_reference'] ?? null,
                'file_path' => $path,
                'status' => $needsValidation ? PaymentProof::STATUS_PENDING : PaymentProof::STATUS_ACCEPTED,
                'reviewed_by' => $needsValidation ? null : $request->user()->id,
                'reviewed_at' => $needsValidation ? null : now(),
            ]);
        }

        $this->logger->log(
            action: 'created',
            entityType: 'invoice',
            entityId: $invoice->id,
            description: "Facture {$invoice->number} générée automatiquement pour l'inscription à la formation {$course->name}",
            newValues: array_filter([
                'invoice' => $invoice->number,
                'total_amount' => $total,
                'discount' => $discountAmount ?: null,
            ]),
            request: $request,
        );

        return $invoice->id;
    }
}
