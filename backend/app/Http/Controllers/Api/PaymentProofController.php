<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\InvoiceStatusMail;
use App\Models\Agency;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ContractService;
use App\Services\FormationEnrollmentActivator;
use App\Services\InvoiceClientCleanupService;
use App\Services\InvoiceRejectionNotifier;
use App\Services\PaymentService;
use App\Services\ScopeService;
use App\Support\InvoiceValidators;
use App\Support\PaymentProofRejectionReason;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * Examen des preuves de paiement par le super-admin / caissier.
 * Permet au caissier de vérifier une preuve soumise par un client (ou un
 * commercial pour un paiement numérique) avant de valider et encaisser.
 */
class PaymentProofController extends Controller
{
    public function __construct(
        private readonly ActivityLogger $logger,
        private readonly PaymentService $paymentService,
        private readonly InvoiceRejectionNotifier $rejections,
        private readonly ContractService $contracts,
        private readonly InvoiceClientCleanupService $clientCleanup,
        private readonly FormationEnrollmentActivator $enrollmentActivator,
    ) {}

    #[OA\Get(
        path: '/api/payment-proofs',
        summary: 'Lister les preuves de paiement avec filtres',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'accepted', 'rejected'])),
            new OA\Parameter(name: 'agency_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'country_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'department_id', in: 'query', description: 'Preuves des factures liées à un contrat du département', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Liste paginée des preuves'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $isCashier = $request->user()?->role?->name === 'caissier';
        $agencyIds = $isCashier
            ? DB::table('user_assignments')
                ->where('user_id', $request->user()->id)
                ->whereNotNull('agency_id')
                ->pluck('agency_id')
                ->all()
            : app(ScopeService::class)->agencyIds($request->user());

        // Les preuves visibles par un caissier suivent strictement ses agences
        // affectées, y compris lorsque la facture est encore en attente.
        $pendingCountryIds = $agencyIds === null || $isCashier
            ? collect()
            : Agency::whereIn('id', $agencyIds)
                ->whereNotNull('country_id')
                ->pluck('country_id')
                ->unique()
                ->values();

        $query = PaymentProof::query()
            // B19 : client (fiche liée, sinon nom saisi) et montant annoncé visibles.
            ->with(['invoice:id,number,client_id,client_name,total_amount,declared_advance,amount_paid,validation_status,status,agency_id', 'invoice.client:id,first_name,last_name,email', 'invoice.items:id,invoice_id,label,quantity,line_total,pass_label', 'submitter:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email'])
            ->when($request->filled('invoice_id'), fn ($q) => $q->where('invoice_id', $request->input('invoice_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('agency_id'), fn ($q) => $q->whereHas('invoice', fn ($inner) => $inner->where('agency_id', $request->input('agency_id'))))
            ->when($request->filled('country_id'), fn ($q) => $q->whereHas('invoice.agency', fn ($inner) => $inner->where('country_id', $request->input('country_id'))))
            ->when($request->filled('department_id'), fn ($q) => $q->whereHas('invoice', fn ($inner) => $inner->whereIn(
                'contract_id',
                Contract::query()->where('department_id', $request->input('department_id'))->select('id')
            )))
            ->when($isCashier, fn ($q) => $q->whereHas('invoice', fn ($inner) => $inner->whereIn('agency_id', $agencyIds)))
            ->when(! $isCashier && $agencyIds !== null, fn ($q) => $q->where(function ($q) use ($agencyIds, $pendingCountryIds) {
                $q->whereHas('invoice', fn ($inner) => $inner->whereIn('agency_id', $agencyIds))
                    ->orWhereHas('invoice', fn ($inner) => $inner->whereNull('agency_id'))
                    ->when($pendingCountryIds->isNotEmpty(), fn ($q) => $q->orWhereHas('invoice', fn ($inner) => $inner
                        ->where('validation_status', Invoice::VALIDATION_PENDING)
                        ->whereHas('agency', fn ($a) => $a->whereIn('country_id', $pendingCountryIds))));
            }))
            ->orderByDesc('created_at');

        return response()->json($query->paginate(min((int) $request->input('per_page', 15), 100)));
    }

    /**
     * Sert le fichier de la preuve (image ou PDF) à partir d'une URL signée.
     * L'autorisation vient de la signature : elle n'est délivrée, côté API, que
     * dans la sérialisation des preuves auxquelles l'appelant a déjà accès.
     */
    public function file(PaymentProof $proof)
    {
        $disk = Storage::disk('public');

        abort_unless(
            $proof->file_path && $disk->exists($proof->file_path),
            404,
            'Fichier de preuve introuvable.'
        );

        return $disk->response($proof->file_path, null, [
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/payment-proof',
        summary: 'Soumettre une preuve de paiement pour une facture (staff)',
        description: 'Permet au commercial (ou tout membre du personnel habilité) de joindre une preuve de paiement à une facture, exactement comme un client. La preuve reste en attente d\'examen par le caissier.',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 201, description: 'Preuve créée'),
            new OA\Response(response: 404, description: 'Facture introuvable'),
            new OA\Response(response: 422, description: 'Facture déjà validée ou rejetée / fichier invalide'),
        ]
    )]
    public function uploadStaffProof(Request $request, Invoice $invoice): JsonResponse
    {
        $this->ensureCashierAgencyAccess($invoice, $request->user());
        abort_if($invoice->validation_status === Invoice::VALIDATION_VALIDATED, 422, 'Cette facture est déjà validée.');
        abort_if($invoice->validation_status === Invoice::VALIDATION_REJECTED, 422, 'Cette facture a été rejetée : elle ne peut plus recevoir de preuve de paiement.');

        abort_if($invoice->hasPendingPayment(), 422, Invoice::PENDING_PAYMENT_MESSAGE);

        $data = $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:jpeg,png,gif,webp', 'max:5120'],
            'payment_method' => ['required', 'string', 'max:30'],
            'phone_number_used' => ['nullable', 'string', 'max:30'],
            // P11 : numéro de transaction obligatoire en mobile money, jamais réutilisé.
            'reference' => \App\Support\TransactionReference::rules(fn () => $request->input('payment_method')),
        ], ['reference.required' => \App\Support\TransactionReference::message()]);

        $path = $request->file('file')->store('payment-proofs', 'public');

        $proof = PaymentProof::create([
            'invoice_id' => $invoice->id,
            'submitted_by' => $request->user()->id,
            'payment_method' => $data['payment_method'],
            'phone_number_used' => $data['phone_number_used'] ?? null,
            'reference' => $data['reference'] ?? null,
            'file_path' => $path,
            'status' => 'pending',
        ]);

        $this->logger->log(
            action: 'proof_submitted',
            entityType: 'invoice',
            entityId: $invoice->id,
            description: "Preuve de paiement (staff, {$data['payment_method']}) soumise pour la facture {$invoice->number}",
            newValues: ['payment_proof' => $proof->id, 'method' => $data['payment_method']],
            request: $request,
        );

        return response()->json([
            'payment_proof' => $proof,
            'url' => Storage::disk('public')->url($path),
        ], 201);
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/pay-remaining',
        summary: 'Régler le reste à payer d\'une facture partielle avec preuve (staff)',
        description: 'Le commercial (ou le vendeur) transmet le montant restant, le mode de paiement et une preuve. La preuve reste en attente : à son acceptation par le caissier, le montant est encaissé automatiquement et un reçu est généré.',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 201, description: 'Preuve de règlement créée, en attente de validation'),
            new OA\Response(response: 422, description: 'Facture non validée / déjà soldée / montant invalide'),
        ]
    )]
    public function payRemaining(Request $request, Invoice $invoice): JsonResponse
    {
        $this->ensureCashierAgencyAccess($invoice, $request->user());
        abort_if($invoice->is_cancelled, 422, 'Impossible de régler une facture annulée.');
        abort_if(
            $invoice->validation_status !== Invoice::VALIDATION_VALIDATED,
            422,
            "La facture doit d'abord être validée par un caissier avant de régler le reste."
        );
        abort_if($invoice->status === 'paid', 422, 'Cette facture est déjà soldée.');

        // Un commercial ne règle que ses propres ventes (il ne peut pas agir sur
        // la facture d'un collègue en saisissant un id arbitraire).
        $this->ensureCanSubmitFor($invoice, $request->user());

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'string', \App\Support\PaymentMethods::rule()],
            'phone_number_used' => ['nullable', 'string', 'max:30'],
            // P11 : numéro de transaction obligatoire en mobile money, jamais réutilisé.
            'reference' => \App\Support\TransactionReference::rules(fn () => $request->input('payment_method')),
            'file' => ['required', 'file', 'image', 'mimes:jpeg,png,gif,webp', 'max:5120'],
        ], ['reference.required' => \App\Support\TransactionReference::message()]);

        $amount = round((float) $data['amount'], 2);

        if ($amount > (float) $invoice->balance_due) {
            throw ValidationException::withMessages([
                'amount' => "Le montant dépasse le reste à payer ({$invoice->balance_due} FCFA).",
            ]);
        }

        // Une seule preuve de règlement en attente à la fois : sinon le caissier
        // pourrait encaisser deux fois le même reste.
        // P23 : n'importe quel paiement en attente bloque (pas seulement un reste à payer).
        if ($invoice->hasPendingPayment()) {
            throw ValidationException::withMessages([
                'amount' => 'Un règlement est déjà en attente de validation par la caissière.',
            ]);
        }

        $path = $request->file('file')->store('payment-proofs', 'public');

        $proof = PaymentProof::create([
            'invoice_id' => $invoice->id,
            'submitted_by' => $request->user()->id,
            'payment_method' => $data['payment_method'],
            'phone_number_used' => $data['phone_number_used'] ?? null,
            'reference' => $data['reference'] ?? null,
            'amount' => $amount,
            'file_path' => $path,
            'status' => PaymentProof::STATUS_PENDING,
        ]);

        $this->logger->log(
            action: 'proof_submitted',
            entityType: 'invoice',
            entityId: $invoice->id,
            description: sprintf(
                'Règlement du reste à payer : %s FCFA (%s) soumis pour la facture %s',
                number_format($amount, 0, ',', ' '),
                $data['payment_method'],
                $invoice->number,
            ),
            newValues: ['payment_proof' => $proof->id, 'amount' => $amount, 'method' => $data['payment_method']],
            request: $request,
            agencyId: $invoice->agency_id,
        );

        return response()->json([
            'payment_proof' => $proof,
            'url' => Storage::disk('public')->url($path),
        ], 201);
    }

    /**
     * Un commercial ne peut soumettre un règlement que pour ses propres factures
     * (commercial_id) ou celles dont il est le vendeur ; les autres profils
     * habilités (caissier, direction, admin) n'ont pas cette restriction.
     */
    private function ensureCanSubmitFor(Invoice $invoice, ?User $user): void
    {
        if (! $user || ! $user->actsAsCommercial()) {
            return;
        }

        $profileId = $user->commercialProfile?->id;

        abort_unless(
            $profileId && ($invoice->commercial_id === $profileId || $invoice->seller_user_id === $user->id),
            403,
            'Vous ne pouvez régler que vos propres factures.'
        );
    }

    private function ensureCashierAgencyAccess(Invoice $invoice, ?User $user): void
    {
        // Direction : directeur général (tout) ou directeur (factures de ses pays).
        if (in_array($user?->role?->name, ['direction-generale', 'directeur'], true)) {
            $agencyIds = app(ScopeService::class)->agencyIds($user);
            abort_unless($agencyIds === null || in_array($invoice->agency_id, $agencyIds, true), 404);

            return;
        }

        if ($user?->role?->name !== 'caissier') {
            return;
        }

        abort_unless(
            $invoice->agency_id !== null
                && DB::table('user_assignments')
                    ->where('user_id', $user->id)
                    ->where('agency_id', $invoice->agency_id)
                    ->exists(),
            404,
        );
    }

    #[OA\Post(
        path: '/api/payment-proofs/{proof}/approve',
        summary: 'Accepter une preuve de paiement',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'proof', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Preuve acceptée'),
            new OA\Response(response: 422, description: 'Preuve déjà traitée'),
        ]
    )]
    public function approve(Request $request, PaymentProof $proof): JsonResponse
    {
        abort_unless(
            InvoiceValidators::allows($request->user()?->role?->name),
            403,
            'Seuls les administrateurs, le directeur général et les caissiers peuvent accepter une preuve de paiement.'
        );

        $this->ensureCashierAgencyAccess($proof->invoice, $request->user());

        return $this->review($request, $proof, PaymentProof::STATUS_ACCEPTED);
    }

    #[OA\Post(
        path: '/api/payment-proofs/{proof}/reject',
        summary: 'Rejeter une preuve de paiement (motif obligatoire)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'proof', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['rejection_code'],
                properties: [
                    new OA\Property(
                        property: 'rejection_code',
                        type: 'string',
                        enum: ['expired_date', 'wrong_amount', 'unreadable', 'wrong_recipient', 'other'],
                        description: 'Motif du rejet (B25). « other » exige une précision dans notes.'
                    ),
                    new OA\Property(property: 'notes', type: 'string', description: 'Précision libre (obligatoire pour « other »)'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Preuve rejetée (facture annulée si c\'était le premier paiement)'),
            new OA\Response(response: 422, description: 'Preuve déjà traitée ou motif manquant'),
        ]
    )]
    public function reject(Request $request, PaymentProof $proof): JsonResponse
    {
        abort_unless(
            InvoiceValidators::allows($request->user()?->role?->name),
            403,
            'Seuls le super-administrateur, le directeur général et le caissier peuvent rejeter une preuve de paiement.'
        );

        $this->ensureCashierAgencyAccess($proof->invoice, $request->user());

        // B25 : motif choisi dans une liste fermée (dont « Date échue »), le
        // texte libre restant disponible et obligatoire pour « Autre ».
        $request->validate([
            'rejection_code' => ['nullable', 'string', Rule::in(PaymentProofRejectionReason::codes())],
            'notes' => ['nullable', 'string', 'max:500', 'required_without:rejection_code'],
        ]);

        if (
            $request->input('rejection_code') === PaymentProofRejectionReason::OTHER
            && trim((string) $request->input('notes')) === ''
        ) {
            throw ValidationException::withMessages([
                'notes' => 'Précisez le motif lorsque vous choisissez « Autre ».',
            ]);
        }

        return $this->review($request, $proof, PaymentProof::STATUS_REJECTED);
    }

    private function review(Request $request, PaymentProof $proof, string $status): JsonResponse
    {
        abort_if($proof->status !== PaymentProof::STATUS_PENDING, 422, 'Cette preuve a déjà été traitée.');
        if ($status === PaymentProof::STATUS_ACCEPTED) {
            // Caisse de l'agence clôturée : la preuve attend la réouverture.
            app(\App\Services\CashClosingService::class)->assertAgencyOpen(Invoice::whereKey($proof->invoice_id)->value('agency_id'));
        }

        $rejectionCode = $status === PaymentProof::STATUS_REJECTED
            ? ($request->input('rejection_code') ?: null)
            : null;
        $rejectionNotes = trim((string) $request->input('notes', ''));
        $rejectionText = PaymentProofRejectionReason::describe($rejectionCode, $rejectionNotes);

        DB::transaction(function () use ($request, $proof, $status, $rejectionCode, $rejectionNotes, $rejectionText) {
            $proof->update([
                'status' => $status,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'rejection_code' => $rejectionCode,
                'notes' => $status === PaymentProof::STATUS_REJECTED ? ($rejectionNotes ?: null) : null,
            ]);

            // Chaînage du workflow : accepter la preuve valide automatiquement la
            // facture, la rejeter la rejette automatiquement. Cela évite les états
            // incohérents (preuve acceptée mais facture rejetée, ou l'inverse).
            $invoice = Invoice::find($proof->invoice_id);

            if ($invoice && $invoice->validation_status === Invoice::VALIDATION_PENDING) {
                if ($status === PaymentProof::STATUS_ACCEPTED) {
                    $this->markInvoiceValidated($invoice, $request->user()->id, $proof);
                } else {
                    $reason = 'Preuve de paiement rejetée : '.$rejectionText;
                    $this->markInvoiceRejected($invoice, $request->user()->id, $reason);
                }
            } elseif (
                $invoice
                && $status === PaymentProof::STATUS_ACCEPTED
                && $invoice->validation_status === Invoice::VALIDATION_VALIDATED
                && ! $invoice->is_cancelled
                && (float) ($proof->amount ?? 0) > 0
            ) {
                // Facture déjà validée (vente partielle) : la preuve porte le
                // montant du reste à payer. L'accepter encaisse automatiquement
                // ce montant — reçu, trésorerie, comptabilité et commissions.
                $this->applyRemainingPayment($invoice, $proof, $request->user()->id);
            } elseif (
                $invoice
                && $status === PaymentProof::STATUS_REJECTED
                && $invoice->validation_status === Invoice::VALIDATION_VALIDATED
                && ! $invoice->is_cancelled
                && (float) $invoice->amount_paid <= 0
            ) {
                // Point 4 : première preuve rejetée sur une facture déjà validée
                // mais rien d'encaissé — la facture est annulée, comme pour une
                // facture encore en attente de validation.
                $this->markInvoiceRejected($invoice, $request->user()->id, 'Preuve de paiement rejetée : '.$rejectionText);
            }

            $this->logger->log(
                action: $status === PaymentProof::STATUS_ACCEPTED ? 'proof_accepted' : 'proof_rejected',
                entityType: 'invoice',
                entityId: $proof->invoice_id,
                description: sprintf(
                    'Preuve de paiement (%s) %s pour la facture %s',
                    $proof->payment_method,
                    $status === PaymentProof::STATUS_ACCEPTED ? 'acceptée' : 'rejetée',
                    $invoice?->number ?? $proof->invoice_id,
                ),
                newValues: array_filter([
                    'proof' => $proof->id,
                    'status' => $status,
                    'rejection_code' => $rejectionCode,
                    'reason' => $rejectionText,
                ], fn ($value) => $value !== null),
                request: $request,
            );
        });

        $invoice = Invoice::with([
            'items',
            'payments',
            'commissionPayments',
            'client',
            'commercial',
            'agency',
            'seller',
            'paymentProofs' => fn ($q) => $q->with(['submitter:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email']),
        ])->find($proof->invoice_id);

        return response()->json([
            'proof' => $proof->fresh(),
            'invoice' => $invoice,
        ]);
    }

    private function markInvoiceValidated(Invoice $invoice, string $userId, PaymentProof $acceptedProof): void
    {
        $invoice->update([
            'validation_status' => Invoice::VALIDATION_VALIDATED,
            'validated_by' => $userId,
            'validated_at' => now(),
            'rejection_reason' => null,
        ]);

        // Facture validée : les inscriptions en attente deviennent effectives.
        $this->enrollmentActivator->activateForInvoice($invoice);

        // L'avance annoncée par le commercial à la création n'a pas été encaissée
        // (il ne peut pas manier de caisse) : elle est appliquée maintenant, au
        // moment où un super-admin / caissier valide la facture via la preuve.
        if ((float) ($invoice->declared_advance ?? 0) > 0 && (float) $invoice->amount_paid === 0.0) {
            // B11 : l'argent a été reçu au dépôt de la preuve, pas à sa validation.
            $this->paymentService->applyPayment(
                invoice: $invoice,
                amount: (float) $invoice->declared_advance,
                method: $invoice->payment_type ?? 'cash',
                isAdvance: true,
                userId: $userId,
                receivedAt: $acceptedProof->created_at,
                reference: $acceptedProof->reference,
            );
        } elseif ($invoice->source === 'client_self' && (float) $invoice->amount_paid === 0.0) {
            // Une commande passée en ligne par le client est réglée intégralement (pas
            // d'avance possible sur ce canal) : accepter la preuve de paiement encaisse
            // donc directement le montant total, et la facture passe en statut "payé".
            $proof = $invoice->paymentProofs()->where('status', PaymentProof::STATUS_ACCEPTED)->latest('reviewed_at')->first();

            $this->paymentService->applyPayment(
                invoice: $invoice,
                amount: (float) $invoice->total_amount,
                method: $proof?->payment_method ?? $invoice->payment_type ?? 'cash',
                isAdvance: false,
                userId: $userId,
                receivedAt: ($proof ?? $acceptedProof)->created_at,
                reference: ($proof ?? $acceptedProof)->reference,
            );
        }

        $this->logger->log('validated', 'invoice', $invoice->id, "Facture {$invoice->number} validée (preuve de paiement acceptée)");

        $this->sendStatusNotification($invoice);
    }

    /**
     * Encaisse le montant d'une preuve de règlement acceptée sur une facture déjà
     * validée : crée le versement (avec son numéro de reçu), alimente la trésorerie
     * et la comptabilité, et calcule commissions / points. Le reçu est visible du
     * caissier comme du commercial (historique des versements de la facture).
     */
    private function applyRemainingPayment(Invoice $invoice, PaymentProof $proof, string $userId): void
    {
        $balance = (float) $invoice->balance_due;

        if ($balance <= 0) {
            return;
        }

        // On plafonne au reste à payer : une preuve acceptée ne peut jamais faire
        // dépasser le total de la facture.
        $amount = min(round((float) $proof->amount, 2), $balance);

        if ($amount <= 0) {
            return;
        }

        $this->paymentService->applyPayment(
            invoice: $invoice,
            amount: $amount,
            method: $proof->payment_method ?: 'cash',
            isAdvance: false,
            userId: $userId,
            receivedAt: $proof->created_at,
            reference: $proof->reference,
        );

        $this->logger->log(
            action: 'paid',
            entityType: 'invoice',
            entityId: $invoice->id,
            description: sprintf(
                'Règlement de %s FCFA (%s) encaissé sur la facture %s (preuve acceptée)',
                number_format($amount, 0, ',', ' '),
                $proof->payment_method,
                $invoice->number,
            ),
            newValues: ['payment_proof' => $proof->id, 'amount' => $amount],
            agencyId: $invoice->agency_id,
        );

        $this->sendStatusNotification($invoice);
    }

    private function markInvoiceRejected(Invoice $invoice, string $userId, string $reason): void
    {
        $invoice->update([
            'validation_status' => Invoice::VALIDATION_REJECTED,
            'validated_by' => $userId,
            'validated_at' => now(),
            'rejection_reason' => $reason,
        ]);

        $this->logger->log('rejected', 'invoice', $invoice->id, "Facture {$invoice->number} rejetée : {$reason}");

        // Rejet du premier paiement (rien encaissé) : la facture est annulée, pas
        // seulement rejetée — elle sort des impayés et des statistiques. Un rejet
        // du règlement du reste à payer, lui, ne touche pas la facture déjà
        // partiellement encaissée : seuls la preuve et son futur versement tombent.
        if ((float) $invoice->amount_paid <= 0) {
            $invoice->update(['cancelled_at' => now()]);
            $invoice->refreshStatus();
            $invoice->save();

            app(\App\Services\InvoiceCancellationService::class)->reverseFinancials($invoice, $userId);

            $this->logger->log(
                'cancelled',
                'invoice',
                $invoice->id,
                "Facture {$invoice->number} annulée (preuve de paiement rejetée : {$reason})",
            );
        }

        $this->rejections->notify($invoice, $reason);

        // Une souscription dont la facture est rejetée avant activation est
        // abandonnée : le contrat en attente est résilié pour permettre au client
        // de souscrire de nouveau au package.
        $this->contracts->cancelPendingForInvoice($invoice, "Facture {$invoice->number} rejetée");

        // Inscription / souscription abandonnée : on annule l'inscription liée et
        // on supprime le client créé pour l'occasion s'il n'a aucune autre activité.
        $this->clientCleanup->cancelLinkedEnrollment($invoice);
        $this->clientCleanup->deleteClientIfCreatedForInvoice($invoice);
    }

    private function sendStatusNotification(Invoice $invoice): void
    {
        $email = $invoice->client?->email;

        if (! $email) {
            return;
        }

        $frontend = rtrim((string) env('FRONTEND_URL', ''), '/');

        // Un SMTP en panne ne doit pas faire échouer la validation / le rejet,
        // déjà enregistré en base à ce stade.
        try {
            Mail::to($email)->send(new InvoiceStatusMail(
                invoice: $invoice,
                clientUrl: $frontend !== '' ? "{$frontend}/mon-compte/factures" : null,
            ));
        } catch (\Throwable $e) {
            Log::error("Échec de l'envoi de l'email de statut de la facture {$invoice->number} : ".$e->getMessage());
        }
    }
}
