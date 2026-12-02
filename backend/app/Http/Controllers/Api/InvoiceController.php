<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreInvoicePaymentRequest;
use App\Http\Requests\Api\StoreInvoiceRequest;
use App\Http\Requests\Api\UpdateInvoiceRequest;
use App\Mail\InvoiceStatusMail;
use App\Models\FormationEnrollment;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\SubscriptionPack;
use App\Models\Course;
use App\Models\PaymentProof;
use App\Models\Product;
use App\Models\Service;
use App\Models\SessionParticipant;
use App\Models\User;
use App\Services\ScopeService;
use App\Support\InvoiceValidators;
use App\Services\AccountingService;
use App\Services\ActivityLogger;
use App\Services\CommercialProfileService;
use App\Services\CommissionService;
use App\Services\ContractService;
use App\Services\DuplicateInvoiceDetector;
use App\Services\FormationEnrollmentActivator;
use App\Services\InvoiceDateService;
use App\Services\InvoiceNumberGenerator;
use App\Services\InvoiceRejectionNotifier;
use App\Services\InvoiceCancellationService;
use App\Services\InvoiceClientCleanupService;
use App\Services\PaymentService;
use App\Services\PendingInvoiceNotifier;
use App\Services\SaleAgencyResolver;
use App\Services\PointsService;
use App\Services\SellerProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly CommercialProfileService $commercialProfiles,
        private readonly InvoiceNumberGenerator $numberGenerator,
        private readonly PointsService $pointsService,
        private readonly CommissionService $commissionService,
        private readonly AccountingService $accountingService,
        private readonly PaymentService $paymentService,
        private readonly ActivityLogger $logger,
        private readonly SellerProfileService $sellerProfiles,
        private readonly PendingInvoiceNotifier $pendingNotifier,
        private readonly SaleAgencyResolver $agencyResolver,
        private readonly InvoiceRejectionNotifier $rejections,
        private readonly ContractService $contracts,
        private readonly InvoiceClientCleanupService $clientCleanup,
        private readonly FormationEnrollmentActivator $enrollmentActivator,
        private readonly DuplicateInvoiceDetector $duplicates,
        private readonly InvoiceDateService $dateService,
    ) {}

    private function scopeByRole($query, ?User $user)
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // Un commercial (ou community-manager) n'accède qu'à ses propres factures
        // (liste et totaux) : rattachées à sa fiche, ou dont il est vendeur / créateur
        // (ventes saisies avant la création de sa fiche vendeur).
        if ($user->actsAsCommercial()) {
            return $query->where(fn ($q) => $this->whereOwnSale($q, $user));
        }

        // Un caissier ne voit que les factures rattachées à ses agences affectées.
        if ($user->role?->name === 'caissier') {
            $agencyIds = DB::table('user_assignments')
                ->where('user_id', $user->id)
                ->whereNotNull('agency_id')
                ->pluck('agency_id')
                ->all();

            return $query->whereIn('agency_id', $agencyIds);
        }

        // Chefs d'agence / de département, directeur général rattaché à un pays :
        // uniquement les factures de leur périmètre (agences de leur espace),
        // plus leurs propres ventes : comme un commercial, ils peuvent vendre
        // pour une autre agence et doivent pouvoir suivre / encaisser ces factures.
        if (in_array($user->role?->name, ['responsable-agence', 'responsable-departement', 'direction-generale', 'directeur'], true)) {
            $agencyIds = app(ScopeService::class)->agencyIds($user);
            if ($agencyIds !== null) {
                return $query->where(function ($q) use ($agencyIds, $user) {
                    $q->whereIn('invoices.agency_id', $agencyIds)
                        ->orWhere(fn ($q) => $this->whereOwnSale($q, $user));
                });
            }
        }

        return $query;
    }

    /** Ventes de l'utilisateur : vendeur, créateur ou commercial rattaché, toutes agences. */
    private function whereOwnSale($query, User $user)
    {
        $profileId = $user->commercialProfile?->id;

        return $query->where('invoices.seller_user_id', $user->id)
            ->orWhere('invoices.created_by', $user->id)
            ->when($profileId, fn ($q) => $q->orWhere('invoices.commercial_id', $profileId));
    }

    private function ensureInvoiceInScope(Invoice $invoice, ?User $user): void
    {
        abort_unless(
            $this->scopeByRole(Invoice::query(), $user)->whereKey($invoice->id)->exists(),
            404,
        );
    }

    #[OA\Get(
        path: '/api/invoices',
        summary: 'Lister les factures avec filtres, pagination et totaux',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', description: 'Recherche par numéro, nom client ou email client', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: 'Filtrer par statut (séparable par virgule)', schema: new OA\Schema(type: 'string', enum: ['unpaid', 'partial', 'paid', 'cancelled'])),
            new OA\Parameter(name: 'validation_status', in: 'query', description: 'Filtrer par statut de validation (séparable par virgule)', schema: new OA\Schema(type: 'string', enum: ['pending', 'validated', 'rejected'])),
            new OA\Parameter(name: 'agency_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'mine', in: 'query', description: 'Uniquement les ventes de l\'utilisateur connecté, toutes agences', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'country_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'client_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'commercial_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'from', in: 'query', description: 'Date début (Y-m-d)', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', description: 'Date fin (Y-m-d)', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'include_cancelled', in: 'query', description: 'Inclure les factures annulées', schema: new OA\Schema(type: 'boolean', default: false)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Liste paginée + totaux (revenue, outstanding, advances)'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        // B8 : par défaut, la liste montre TOUTES les factures non annulées, quel
        // que soit leur statut de validation (en attente, validée, rejetée). Une
        // facture annulée ne revient que si on la demande explicitement : filtre
        // « Annulée » ou include_cancelled=1.
        $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $request->status))));
        $wantsCancelled = in_array('cancelled', $statuses, true);

        $base = $this->scopeByRole(Invoice::query(), $request->user())
            // Agency : factures des contrats (packages / prestations), éventuellement d'un département.
            ->when($request->boolean('from_contracts'), fn ($q) => $q->whereNotNull('invoices.contract_id'))
            ->when($request->contract_department_id, fn ($q, $departmentId) => $q->whereIn(
                'invoices.contract_id',
                \App\Models\Contract::query()->where('department_id', $departmentId)->select('id')
            ))
            ->when($request->contract_id, fn ($q, $contractId) => $q->where('invoices.contract_id', $contractId))
            ->when($request->boolean('from_enrollments'), fn ($q) => $q->whereIn(
                'invoices.id',
                FormationEnrollment::query()->whereNotNull('invoice_id')->pluck('invoice_id')
            ))
            ->when($request->course_id, fn ($q, $courseId) => $q->whereIn(
                'invoices.id',
                FormationEnrollment::query()->where('course_id', $courseId)
                    ->whereNotNull('invoice_id')->pluck('invoice_id')
            ))
            ->when($request->session_id, fn ($q, $sessionId) => $q->whereIn(
                'invoices.id',
                FormationEnrollment::query()->whereNotNull('invoice_id')
                    ->whereIn('id', SessionParticipant::query()->where('training_session_id', $sessionId)->pluck('formation_enrollment_id'))
                    ->pluck('invoice_id')
            ))
            ->when($request->search, fn ($q, $s) => $q->where(function ($q) use ($s) {
                $q->where('number', 'like', "%{$s}%")
                    ->when(Schema::hasColumn('invoices', 'client_name'), fn ($q) => $q->orWhere('client_name', 'like', "%{$s}%"))
                    ->orWhereHas('client', fn ($c) => $c->where('first_name', 'like', "%{$s}%")
                        ->orWhere('last_name', 'like', "%{$s}%")
                        ->orWhere('email', 'like', "%{$s}%"));
            }))
            ->when($statuses !== [], function ($q) use ($statuses, $wantsCancelled) {
                // « Annulée » se lit sur cancelled_at, pas sur la colonne status :
                // une facture annulée peut avoir conservé unpaid/partial/paid.
                $paidStatuses = array_values(array_diff($statuses, ['cancelled']));

                $q->where(function ($q) use ($paidStatuses, $wantsCancelled) {
                    if ($paidStatuses !== []) {
                        $q->where(fn ($q) => $q->whereIn('status', $paidStatuses)->whereNull('invoices.cancelled_at'));
                    }

                    if ($wantsCancelled) {
                        $q->orWhereNotNull('invoices.cancelled_at');
                    }
                });
            })
            ->when($request->validation_status, function ($q, $s) {
                $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $s))));
                $q->whereIn('invoices.validation_status', $statuses);
            })
            // « Mes ventes » : les factures du vendeur connecté, quelle que soit l'agence.
            ->when($request->boolean('mine'), fn ($q) => $q->where(fn ($q) => $this->whereOwnSale($q, $request->user())))
            ->when($request->agency_id, fn ($q, $id) => $q->where('agency_id', $id))
            ->when($request->country_id, fn ($q, $id) => $q->whereHas('agency', fn ($a) => $a->where('country_id', $id)))
            ->when($request->client_id, fn ($q, $id) => $q->where('client_id', $id))
            ->when($request->commercial_id, fn ($q, $id) => $q->where('commercial_id', $id))
            ->when($request->from, fn ($q, $d) => $q->whereDate('invoice_date', '>=', $d))
            ->when($request->to, fn ($q, $d) => $q->whereDate('invoice_date', '<=', $d))
            // B8 : les annulées sont masquées par défaut mais restent consultables
            // (filtre « Annulée » ou include_cancelled) ; aucune n'est supprimée.
            ->when(
                ! $request->boolean('include_cancelled') && ! $wantsCancelled,
                fn ($q) => $q->whereNull('invoices.cancelled_at')
            );

        // Totaux : jamais les factures annulées, même quand la liste les montre.
        $totals = (clone $base)->whereNull('invoices.cancelled_at')->selectRaw(
            'coalesce(sum(amount_paid), 0) as revenue, '
            ."coalesce(sum(case when status in ('unpaid','partial') then total_amount - amount_paid else 0 end), 0) as outstanding"
        )->first();

        $advances = (clone $base)
            ->whereNull('invoices.cancelled_at')
            ->whereIn('status', ['unpaid', 'partial'])
            ->join('invoice_payments', 'invoice_payments.invoice_id', '=', 'invoices.id')
            ->where('invoice_payments.is_advance', true)
            ->sum('invoice_payments.amount');

        $perPage = min((int) $request->input('per_page', 15), 100);

        $paginator = $base
            // Lignes (articles vendus) : affichées dans « Paiements à valider ».
            ->with(['client:id,first_name,last_name,email,client_number,phone', 'commercial:id,first_name,last_name,email,phone', 'agency:id,name,code,city,address,phone,email', 'items:id,invoice_id,label,quantity,unit_price,line_total,pass_tier,pass_label'])
            ->withCount(['paymentProofs' => fn ($q) => $q->where('status', PaymentProof::STATUS_PENDING)])
            // sort=last_activity : dernière activité (vente ou dernier versement)
            // d'abord — un reste à payer réglé aujourd'hui sur une facture du mois
            // dernier remonte en tête (fiche commercial, « Factures liées »).
            ->when($request->input('sort') === 'last_activity', fn ($q) => $q
                ->addSelect([
                    'last_payment_at' => InvoicePayment::query()
                        ->selectRaw('max(paid_at)')
                        ->whereColumn('invoice_payments.invoice_id', 'invoices.id'),
                ])
                ->orderByRaw(
                    'case when (select max(p.paid_at) from invoice_payments p where p.invoice_id = invoices.id) > invoices.invoice_date '
                    .'then (select max(p.paid_at) from invoice_payments p where p.invoice_id = invoices.id) else invoices.invoice_date end desc'
                ))
            // Une facture annulée garde sa place : l'ordre suit la date et le
            // numéro de la facture, que l'annulation ne change pas.
            ->orderByDesc('invoice_date')
            ->orderByDesc('number')
            ->paginate($perPage);

        // Le paginateur brut sérialise ses champs à plat (total, current_page, ... au
        // premier niveau), pas sous "meta" comme les autres endpoints paginés de l'app
        // (AnonymousResourceCollection). Les nombreux consommants front (badge de
        // notification, pagination des listes de factures...) lisent tous
        // res.invoices.meta.total : sans cet enveloppe, ce champ est undefined et ces
        // compteurs restent bloqués à 0 silencieusement.
        return response()->json([
            'invoices' => [
                'data' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
                'links' => [
                    'first' => $paginator->url(1),
                    'last' => $paginator->url($paginator->lastPage()),
                    'prev' => $paginator->previousPageUrl(),
                    'next' => $paginator->nextPageUrl(),
                ],
            ],
            'totals' => [
                'revenue' => (float) $totals->revenue,
                'outstanding' => (float) $totals->outstanding,
                'advances' => (float) $advances,
            ],
        ]);
    }

    #[OA\Post(
        path: '/api/invoices',
        summary: 'Créer une facture (lignes + avance éventuelle)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Facture créée'),
            new OA\Response(response: 422, description: 'Validation échouée'),
        ]
    )]
    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $data = $request->validated();

        // L'avance est obligatoire pour tout total > 0 : contrôle commun à tous
        // les rôles, appliqué à l'intérieur de la transaction (cf. ci-dessous).
        //
        // NOTE : aucun blocage de périmètre sur l'agence de la vente. Les rôles
        // autorisés à vendre (chef d'agence, commercial, caissier…) peuvent
        // facturer un article d'une autre agence ; la facture est alors rattachée
        // à l'agence choisie (SaleAgencyResolver).
        $invoice = DB::transaction(function () use ($data, $request) {
            $items = collect($data['items'])->map(function (array $line) {
                $service = isset($line['service_id']) ? Service::find($line['service_id']) : null;
                $product = isset($line['product_id']) ? Product::find($line['product_id']) : null;
                $course = isset($line['course_id']) ? Course::find($line['course_id']) : null;
                $package = isset($line['package_id']) ? SubscriptionPack::find($line['package_id']) : null;

                if (count(array_filter([$service, $product, $course, $package])) > 1) {
                    throw ValidationException::withMessages([
                        'items' => 'Une ligne ne peut pas référencer à la fois un service et un produit.',
                    ]);
                }

                $passTier = $line['pass_tier'] ?? null;
                $pass = null;

                if ($passTier) {
                    if (! $service || ! $service->is_seminar) {
                        throw ValidationException::withMessages([
                            'items' => 'Un pass séminaire ne peut être choisi que pour un service séminaire.',
                        ]);
                    }

                    $pass = $service->seminarTiers()->where('tier', $passTier)->first();

                    if (! $pass) {
                        throw ValidationException::withMessages([
                            'items' => "Le pass {$passTier} n'existe pas pour ce séminaire.",
                        ]);
                    }
                }

                // Formation / package : prix effectif (promotion comprise) si l'écran
                // envoie le prix normal ou rien.
                $catalogPrice = match (true) {
                    $course !== null => $this->offerUnitPrice((float) $course->price, (float) $course->effective_price, $line['unit_price'] ?? null),
                    $package !== null => $this->offerUnitPrice((float) $package->price_per_month, (float) $package->effective_price, $line['unit_price'] ?? null),
                    default => $this->catalogUnitPrice($service, $line['unit_price'] ?? null),
                };

                // T8.1 : chaque ligne doit relever d'une catégorie. Elle est choisie
                // explicitement pour une ligne libre, sinon déduite du service ou du
                // produit ; une inscription (Academy) et un package (Agency) ont leur
                // rubrique fixe et n'ont pas besoin de catégorie.
                $categoryId = $line['category_id'] ?? $service?->category_id ?? $product?->category_id ?? null;

                if (! $categoryId && ! $course && ! $package) {
                    throw ValidationException::withMessages([
                        'items' => 'Chaque ligne doit avoir une catégorie : choisissez un service, un produit ou une catégorie.',
                    ]);
                }

                return [
                    'service_id' => $service?->id,
                    'product_id' => $product?->id,
                    'course_id' => $course?->id,
                    'package_id' => $package?->id,
                    'category_id' => $categoryId,
                    'label' => $line['label'] ?? $service?->name ?? $product?->name ?? $course?->name ?? $package?->name,
                    'unit_price' => $pass ? (float) $pass->price : $catalogPrice,
                    'quantity' => (int) $line['quantity'],
                    'pass_tier' => $pass?->tier,
                    'pass_label' => $pass?->label,
                ];
            });

            $subtotal = round($items->sum(fn ($l) => $l['unit_price'] * $l['quantity']), 2);

            $discount = round((float) ($data['discount'] ?? 0), 2);
            if ($discount < 0 || $discount > $subtotal) {
                throw ValidationException::withMessages([
                    'discount' => 'La remise ne peut pas dépasser le montant total de la facture.',
                ]);
            }

            $vatRate = round((float) ($data['vat_rate'] ?? 0), 2);
            $afterDiscount = max(0, $subtotal - $discount);
            $vatAmount = round($afterDiscount * ($vatRate / 100), 2);
            $total = round($afterDiscount + $vatAmount, 2);

            if ($total > 0 && (float) ($data['advance'] ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'advance' => "L'avance est obligatoire.",
                ]);
            }

            if (! empty($data['advance']) && (float) $data['advance'] > $total) {
                throw ValidationException::withMessages([
                    'advance' => "L'avance ne peut pas dépasser le total de la facture ({$total} FCFA).",
                ]);
            }

            // Les rôles validateurs (super-admin, directeur général, caissier)
            // valident directement leurs ventes. Toutes les autres factures
            // (commerciaux, chefs d'agence / de département…) commencent en attente.
            $creatorRole = $request->user()->role?->name;
            $isCommercialSale = $request->user()->actsAsCommercial();
            $needsPaymentProof = $isCommercialSale
                || in_array($creatorRole, ['responsable-agence', 'responsable-departement'], true);
            $needsValidation = ! InvoiceValidators::allows($creatorRole);

            // Une vente faite par un commercial est automatiquement rattachée à son propre
            // profil même si l'écran de saisie n'envoie pas commercial_id (vente rapide, etc.).
            // Sans cette affectation, la facture serait orpheline : invisible dans ses factures
            // récentes et exclue de ses stats (nombre de ventes, CA, commission).
            // Le vendeur peut aussi être désigné par son compte utilisateur : la
            // fiche manquante est créée à la volée.
            if (! empty($data['commercial_id'])) {
                $data['commercial_id'] = $this->commercialProfiles
                    ->resolve($data['commercial_id'], $data['agency_id'] ?? null)?->id;
            }

            $commercialId = $data['commercial_id'] ?? null;
            if ($isCommercialSale && ! $commercialId) {
                $commercialId = $this->commercialProfiles
                    ->ensureFor($request->user(), $data['agency_id'] ?? null)?->id;
            }
            if ($creatorRole === 'responsable-agence' && ! $commercialId) {
                $commercialId = $request->user()->commercialProfile?->id;
            }

            // T8.1 : la vente est toujours attribuée à un commercial. À défaut de
            // commercial désigné, le vendeur indiqué reçoit sa fiche vendeur.
            if (! $commercialId && ! empty($data['seller_user_id'])) {
                $seller = User::find($data['seller_user_id']);
                // N'importe quel compte du staff (formateur, caissier…) : fiche
                // « employé » créée à la volée (ensureFor ne couvre que les rôles commerciaux).
                if ($seller && ! $seller->is_client) {
                    $commercialId = $this->commercialProfiles->ensureForAny($seller, $data['agency_id'] ?? null)->id;
                }
            }

            if (! $commercialId) {
                throw ValidationException::withMessages([
                    'commercial_id' => 'Renseignez le commercial (vendeur) de la vente.',
                ]);
            }

            $agencyId = $this->agencyResolver->resolve(
                $data['agency_id'] ?? null,
                $request->user(),
                $commercialId,
                $data['seller_user_id'] ?? null,
            );

            $dateResolution = $this->dateService->resolveDate(
                $request->user(),
                $data['invoice_date'] ?? null,
                now()->toDateString(),
                $data['date_override_reason'] ?? null,
                $agencyId,
            );

            $invoice = Invoice::create([
                'number' => $this->numberGenerator->next(),
                // Vente saisie hors agence (page pays, admin sans agence) : agence du
                // vendeur, sinon la facture échappe au bilan du jour et à la caisse.
                'agency_id' => $agencyId,
                'client_id' => $data['client_id'] ?? null,
                'client_name' => $data['client_name'] ?? null,
                'commercial_id' => $commercialId,
                'seller_user_id' => $data['seller_user_id'] ?? $request->user()->id,
                'created_by' => $request->user()->id,
                'invoice_date' => $dateResolution['date'],
                'payment_type' => $data['payment_type'] ?? null,
                'payer_phone' => $data['payer_phone'] ?? null,
                'total_amount' => $total,
                'amount_paid' => 0,
                'declared_advance' => ! empty($data['advance']) ? (float) $data['advance'] : null,
                'discount' => $discount,
                'vat_rate' => $vatRate,
                'status' => 'unpaid',
                'validation_status' => $needsValidation ? Invoice::VALIDATION_PENDING : Invoice::VALIDATION_VALIDATED,
                'source' => $needsValidation ? 'in_person' : 'in_person',
                'comment' => $data['comment'] ?? null,
            ]);

            // Un vendeur formateur (employé de l'agence) obtient son profil vendeur
            // à la première vente, sans inventer de taux (commission_type=none).
            if (($data['seller_user_id'] ?? null) && $data['seller_user_id'] !== $request->user()->id) {
                $seller = User::find($data['seller_user_id']);
                if ($seller) {
                    $this->sellerProfiles->ensureForUser($seller, $invoice->agency_id);
                }
            } else {
                $this->sellerProfiles->ensureForUser($request->user(), $invoice->agency_id);
            }

            foreach ($items as $line) {
                $invoice->items()->create([
                    'service_id' => $line['service_id'],
                    'product_id' => $line['product_id'] ?? null,
                    'package_id' => $line['package_id'] ?? null,
                    'course_id' => $line['course_id'] ?? null,
                    'category_id' => $line['category_id'] ?? null,
                    'label' => $line['label'],
                    'unit_price' => $line['unit_price'],
                    'quantity' => $line['quantity'],
                    'line_total' => round($line['unit_price'] * $line['quantity'], 2),
                    'pass_tier' => $line['pass_tier'],
                    'pass_label' => $line['pass_label'],
                ]);
            }

            // Ligne formation : le client est inscrit à la formation (module Academy),
            // l'inscription est rattachée à cette facture. Facture en attente de
            // validation : l'inscription reste en attente jusqu'à la validation.
            if ($invoice->client_id) {
                foreach ($items->pluck('course_id')->filter()->unique() as $courseId) {
                    $enrollment = FormationEnrollment::create([
                        'course_id' => $courseId,
                        'learner_user_id' => $invoice->client_id,
                        'invoice_id' => $invoice->id,
                        'seller_user_id' => $invoice->seller_user_id,
                        'enrolled_at' => now(),
                        'status' => $this->enrollmentActivator->initialStatusFor($invoice),
                    ]);

                    if ($enrollment->status === FormationEnrollment::STATUS_ENROLLED) {
                        $this->enrollmentActivator->assignToAvailableSessions($enrollment);
                    }
                }
            }

            // Preuve de paiement jointe à la création de la facture : le commercial
            // doit toujours en fournir une (capture OM / MoMo, reçu, photo…).
            // Elle sera examinée par le caissier avant validation et encaissement.
            if ($request->hasFile('proof_file')) {
                $request->validate(['proof_file' => ['required', 'file', 'image', 'mimes:jpeg,png,gif,webp', 'max:5120']]);

                $path = $request->file('proof_file')->store('payment-proofs', 'public');

                PaymentProof::create([
                    'invoice_id' => $invoice->id,
                    'submitted_by' => $request->user()->id,
                    'payment_method' => $data['payment_type'] ?? 'cash',
                    'phone_number_used' => $data['payer_phone'] ?? null,
                    'reference' => $data['transaction_reference'] ?? null,
                    'file_path' => $path,
                    'status' => $needsValidation ? PaymentProof::STATUS_PENDING : PaymentProof::STATUS_ACCEPTED,
                    'reviewed_by' => $needsValidation ? null : $request->user()->id,
                    'reviewed_at' => $needsValidation ? null : now(),
                ]);
            } elseif ($needsPaymentProof) {
                throw ValidationException::withMessages([
                    'proof_file' => 'Une preuve de paiement est obligatoire pour une vente effectuée par un vendeur soumis à validation.',
                ]);
            }

            if (! $needsValidation && ! empty($data['advance'])) {
                $advancePaidAt = $dateResolution['overridden']
                    ? \Illuminate\Support\Carbon::parse($dateResolution['date'])->setTimeFrom(now())
                    : null;
                $this->applyPayment($invoice, (float) $data['advance'], $data['payment_type'] ?? 'cash', true, $request->user()->id, $advancePaidAt, $data['transaction_reference'] ?? null);
            }

            if ($dateResolution['overridden'] && $dateResolution['reason'] !== null) {
                $this->dateService->logOverride(
                    'invoice',
                    $invoice->id,
                    $dateResolution['old_date'],
                    $dateResolution['date'],
                    $dateResolution['reason'],
                    $invoice->agency_id,
                );
            }

            $this->logger->log(
                'created',
                'invoice',
                $invoice->id,
                "Facture {$invoice->number} créée ({$total} FCFA)",
                newValues: $invoice->only(['number', 'total_amount', 'status']),
                agencyId: $invoice->agency_id,
            );

            return $invoice;
        });

        // Hors transaction : l'email ne part que pour une facture réellement
        // enregistrée, et un SMTP lent ou en panne ne fait pas échouer la vente.
        if ($invoice->validation_status === Invoice::VALIDATION_PENDING) {
            $this->pendingNotifier->notify($invoice);
        }

        return response()->json($this->withDuplicateWarning(
            $invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency', 'seller'])
        ), 201);
    }

    #[OA\Get(
        path: '/api/invoices/{invoice}',
        summary: 'Détail d\'une facture (lignes, paiements, solde)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Détail de la facture'),
        ]
    )]
    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        $this->ensureInvoiceInScope($invoice, $request->user());

        $invoice->load([
            'items',
            // Caissier et compte : affichés dans l'historique et sur le reçu de chaque versement.
            'payments' => fn ($q) => $q->with(['receiver:id,first_name,last_name,email', 'treasuryAccount:id,name,type'])
                ->orderBy('paid_at')->orderBy('created_at'),
            'commissionPayments',
            // Cahier §1 : date de validation affichée avec son auteur.
            'validator:id,first_name,last_name,email',
            'client',
            'commercial',
            'agency',
            'seller',
            'paymentProofs' => fn ($q) => $q->with(['submitter:id,first_name,last_name,email', 'reviewer:id,first_name,last_name,email']),
        ]);

        return response()->json(array_merge($invoice->toArray(), [
            'print' => $this->printData($invoice),
        ]));
    }

    /**
     * Données du modèle de facture imprimable : émetteur (entité du pays de
     * l'agence), destinataire, description et période de chaque ligne.
     */
    /**
     * Prix unitaire d'une ligne catalogue. Un service en promotion se vend au
     * prix promotionnel : si l'écran envoie le prix normal (catalogue chargé
     * avant la promo, saisie par défaut), on le remplace par le prix promo pour
     * que la facture, la comptabilité et les commissions portent le bon montant.
     * Un prix saisi différent (remise négociée) est conservé.
     */
    private function catalogUnitPrice(?Service $service, mixed $requested): float
    {
        if ($requested === null || $requested === '') {
            return (float) ($service?->effective_price ?? 0);
        }

        $requested = (float) $requested;

        if ($service && abs($requested - (float) $service->price) < 0.005) {
            return min($requested, (float) $service->effective_price);
        }

        return $requested;
    }

    /** Prix d'une formation / d'un package : le prix normal envoyé devient le prix effectif. */
    private function offerUnitPrice(float $regular, float $effective, mixed $requested): float
    {
        if ($requested === null || $requested === '') {
            return $effective;
        }

        $requested = (float) $requested;

        return abs($requested - $regular) < 0.005 ? min($requested, $effective) : $requested;
    }

    private function printData(Invoice $invoice): array
    {
        $country = $invoice->agency?->geoCountry;
        $settings = $country?->invoice_settings ?? [];
        $identity = app(\App\Services\DocumentIdentityResolver::class)->forInvoice($invoice);

        // Inscription Academy : modules du cours en description, dates de la session.
        $enrollment = FormationEnrollment::with(['course.modules', 'sessionParticipants.session'])
            ->where('invoice_id', $invoice->id)
            ->first();
        $session = $enrollment?->sessionParticipants->first()?->session;
        $modules = $enrollment?->course?->modules?->sortBy('order_index')->pluck('name')->values() ?? collect();

        $serviceDescriptions = Service::whereIn('id', $invoice->items->pluck('service_id')->filter())
            ->pluck('description', 'id');

        $client = $invoice->client;

        return [
            'issuer' => [
                'company_name' => $settings['company_name'] ?? null,
                'header_lines' => $settings['header_lines'] ?? implode("\n", array_filter([
                    $invoice->agency?->address,
                    $invoice->agency?->city,
                    $invoice->agency?->phone ? 'Téléphone : '.$invoice->agency->phone : null,
                    $invoice->agency?->email ? 'E-mail : '.$invoice->agency->email : null,
                ])),
                'footer_lines' => $settings['footer_lines'] ?? null,
                // P10 : cachet et signature du département, sinon de l'agence, du pays, du groupe.
                'stamp_url' => $identity['stamp_url'],
                'signature_url' => $identity['signature_url'],
                'signatory' => $identity['signatory'],
                'payment_accounts' => $settings['payment_accounts'] ?? [],
            ],
            'recipient' => [
                'name' => $invoice->client_label,
                'country' => $client?->geoCountry?->name ?? $client?->country ?? $country?->name,
                'phone' => $client?->phone,
                'email' => $client?->email,
            ],
            'items' => $invoice->items->map(fn ($item) => [
                'id' => $item->id,
                'description' => $enrollment
                    ? ($modules->isNotEmpty()
                        ? $modules->map(fn ($name, $i) => ($i + 1).'- '.$name)->implode("\n")
                        : $enrollment->course?->description)
                    : ($item->service_id ? $serviceDescriptions->get($item->service_id) : null),
                'period_start' => $session?->start_at?->toDateString(),
                'period_end' => $session?->end_at?->toDateString(),
            ])->values(),
        ];
    }

    #[OA\Put(
        path: '/api/invoices/{invoice}',
        summary: 'Modifier une facture en attente (informations, lignes et totaux)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Facture modifiée'),
        ]
    )]
    public function update(UpdateInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $this->ensureInvoiceInScope($invoice, $request->user());
        abort_if($invoice->is_cancelled, 422, 'Impossible de modifier une facture annulée.');
        abort_if($invoice->validation_status === Invoice::VALIDATION_VALIDATED, 422, 'Une facture validée ne peut plus être modifiée.');
        abort_unless($invoice->created_by === $request->user()->id, 403, 'Seul le créateur de la facture peut la modifier.');

        abort_if(
            $invoice->payments()->exists() || (float) $invoice->amount_paid > 0,
            422,
            'Une facture ayant déjà reçu un paiement ne peut plus être modifiée.'
        );

        $data = $request->validated();
        // Le vendeur peut être désigné par son compte utilisateur (fiche créée
        // à la volée) ; le champ reste modifiable avant tout paiement.
        if (! empty($data['commercial_id'])) {
            $data['commercial_id'] = $this->commercialProfiles
                ->resolve($data['commercial_id'], $invoice->agency_id)?->id;
        }
        $old = $invoice->only([
            'client_id', 'client_name', 'commercial_id', 'seller_user_id', 'invoice_date', 'payment_type',
            'payer_phone', 'total_amount', 'declared_advance', 'discount', 'vat_rate', 'comment',
        ]);

        $dateResolution = $this->dateService->resolveDate(
            $request->user(),
            $data['invoice_date'] ?? null,
            $invoice->invoice_date->toDateString(),
            $data['date_override_reason'] ?? null,
            $invoice->agency_id,
        );

        DB::transaction(function () use ($data, $invoice, $dateResolution) {
            $updates = [];
            foreach ([
                'client_id', 'client_name', 'commercial_id', 'seller_user_id', 'payment_type',
                'payer_phone', 'comment',
            ] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if ($dateResolution['overridden']) {
                $updates['invoice_date'] = $dateResolution['date'];
            }

            if (array_key_exists('client_id', $data) || array_key_exists('client_name', $data)) {
                if (($data['client_id'] ?? null) !== null) {
                    $updates['client_name'] = null;
                } elseif (($data['client_name'] ?? null) !== null) {
                    $updates['client_id'] = null;
                } else {
                    $updates['client_id'] = null;
                    $updates['client_name'] = null;
                }
            }

            if (array_key_exists('items', $data)) {
                $existingItems = $invoice->items()->get()->keyBy('id');
                $retainedIds = [];
                $normalizedItems = [];

                foreach ($data['items'] as $index => $line) {
                    if (! empty($line['service_id']) && ! empty($line['product_id'])) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => 'Une ligne ne peut pas référencer à la fois un service et un produit.',
                        ]);
                    }

                    $existing = ! empty($line['id']) ? $existingItems->get($line['id']) : null;
                    if (! empty($line['id']) && ! $existing) {
                        throw ValidationException::withMessages([
                            "items.{$index}.id" => 'Cette ligne ne fait pas partie de la facture.',
                        ]);
                    }

                    $service = ! empty($line['service_id']) ? Service::find($line['service_id']) : null;
                    $product = ! empty($line['product_id']) ? Product::find($line['product_id']) : null;
                    $passTier = $line['pass_tier'] ?? null;
                    $pass = null;

                    if ($passTier) {
                        if (! $service || ! $service->is_seminar) {
                            throw ValidationException::withMessages([
                                "items.{$index}.pass_tier" => 'Un pass séminaire ne peut être choisi que pour un service séminaire.',
                            ]);
                        }
                        $pass = $service->seminarTiers()->where('tier', $passTier)->first();
                        if (! $pass) {
                            throw ValidationException::withMessages([
                                "items.{$index}.pass_tier" => "Le pass {$passTier} n'existe pas pour ce séminaire.",
                            ]);
                        }
                    }

                    // Ligne ajoutée pendant une promotion : le prix promotionnel s'applique.
                    $unitPrice = $pass
                        ? (float) $pass->price
                        : ($existing ? (float) $line['unit_price'] : $this->catalogUnitPrice($service, $line['unit_price']));

                    // T8.1 : catégorie de la ligne (déduite du service/produit, sinon
                    // choisie). Une ligne qui conserve un package ou une prestation a
                    // sa rubrique fixe (Agency).
                    $categoryId = $line['category_id'] ?? $service?->category_id ?? $product?->category_id ?? null;
                    $fixedRubric = $existing && ($existing->package_id || $existing->prestation_id || $existing->course_id);

                    if (! $categoryId && ! $fixedRubric) {
                        throw ValidationException::withMessages([
                            "items.{$index}.category_id" => 'Chaque ligne doit avoir une catégorie.',
                        ]);
                    }

                    $normalizedItems[] = [
                        'existing' => $existing,
                        'attributes' => [
                            'service_id' => $service?->id,
                            'product_id' => $product?->id,
                            'category_id' => $categoryId,
                            'label' => $line['label'] ?? $service?->name ?? $product?->name ?? '',
                            'unit_price' => $unitPrice,
                            'quantity' => (int) $line['quantity'],
                            'line_total' => round($unitPrice * (int) $line['quantity'], 2),
                            'pass_tier' => $pass?->tier,
                            'pass_label' => $pass?->label,
                        ],
                    ];

                    if ($existing) {
                        $retainedIds[] = $existing->id;
                    }
                }

                $subtotal = round(collect($normalizedItems)->sum(fn ($line) => $line['attributes']['line_total']), 2);
                $discount = round((float) ($data['discount'] ?? $invoice->discount ?? 0), 2);
                if ($discount > $subtotal) {
                    throw ValidationException::withMessages([
                        'discount' => 'La remise ne peut pas dépasser le montant total de la facture.',
                    ]);
                }

                $vatRate = round((float) ($data['vat_rate'] ?? $invoice->vat_rate ?? 0), 2);
                $total = round(($subtotal - $discount) * (1 + $vatRate / 100), 2);
                $advance = array_key_exists('advance', $data)
                    ? (float) ($data['advance'] ?? 0)
                    : (float) ($invoice->declared_advance ?? 0);
                if ($advance > $total) {
                    throw ValidationException::withMessages([
                        'advance' => "L'avance ne peut pas dépasser le total de la facture ({$total} FCFA).",
                    ]);
                }

                $updates['total_amount'] = $total;
                $updates['discount'] = $discount;
                $updates['vat_rate'] = $vatRate;
                $updates['declared_advance'] = $advance > 0 ? $advance : null;

                foreach ($normalizedItems as $line) {
                    $attributes = $line['attributes'];
                    if ($line['existing']) {
                        $keepsExistingLink = ! $attributes['service_id'] && ! $attributes['product_id'];
                        $attributes['package_id'] = $keepsExistingLink ? $line['existing']->package_id : null;
                        $attributes['prestation_id'] = $keepsExistingLink ? $line['existing']->prestation_id : null;
                        $attributes['is_pass_through'] = $keepsExistingLink && $line['existing']->is_pass_through;
                        $line['existing']->update($attributes);
                    } else {
                        $invoice->items()->create($attributes);
                    }
                }

                $invoice->items()->when(
                    count($retainedIds) > 0,
                    fn ($query) => $query->whereNotIn('id', $retainedIds),
                    fn ($query) => $query,
                )->delete();
            } else {
                $hasFinancialUpdate = array_key_exists('discount', $data)
                    || array_key_exists('vat_rate', $data)
                    || array_key_exists('advance', $data);
                if ($hasFinancialUpdate) {
                    $subtotal = round((float) $invoice->items()->sum('line_total'), 2);
                    $discount = round((float) ($data['discount'] ?? $invoice->discount ?? 0), 2);
                    $vatRate = round((float) ($data['vat_rate'] ?? $invoice->vat_rate ?? 0), 2);
                    if ($discount > $subtotal) {
                        throw ValidationException::withMessages([
                            'discount' => 'La remise ne peut pas dépasser le montant total de la facture.',
                        ]);
                    }

                    $total = round(($subtotal - $discount) * (1 + $vatRate / 100), 2);
                    $advance = array_key_exists('advance', $data)
                        ? (float) ($data['advance'] ?? 0)
                        : (float) ($invoice->declared_advance ?? 0);
                    if ($advance > $total) {
                        throw ValidationException::withMessages([
                            'advance' => "L'avance ne peut pas dépasser le total de la facture ({$total} FCFA).",
                        ]);
                    }

                    $updates['total_amount'] = $total;
                    $updates['discount'] = $discount;
                    $updates['vat_rate'] = $vatRate;
                    if (array_key_exists('advance', $data)) {
                        $updates['declared_advance'] = $advance > 0 ? $advance : null;
                    }
                }
            }

            $invoice->update($updates);
            if (! empty($updates['seller_user_id'])) {
                $seller = User::find($updates['seller_user_id']);
                if ($seller) {
                    $this->sellerProfiles->ensureForUser($seller, $invoice->agency_id);
                }
            }
        });

        if ($dateResolution['overridden'] && $dateResolution['reason'] !== null) {
            $this->dateService->logOverride(
                'invoice',
                $invoice->id,
                $dateResolution['old_date'],
                $dateResolution['date'],
                $dateResolution['reason'],
                $invoice->agency_id,
            );
        }

        $this->logger->log(
            'updated',
            'invoice',
            $invoice->id,
            "Facture {$invoice->number} modifiée",
            oldValues: $old,
            newValues: $invoice->fresh()->only([
                'client_id', 'client_name', 'commercial_id', 'seller_user_id', 'invoice_date', 'payment_type',
                'payer_phone', 'total_amount', 'declared_advance', 'discount', 'vat_rate', 'comment',
            ]),
            agencyId: $invoice->agency_id,
        );

        return response()->json($invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency', 'seller']));
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/payments',
        summary: 'Encaisser un paiement (statut recalculé, points/commission si soldée)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paiement enregistré'),
            new OA\Response(response: 422, description: 'Montant invalide, facture annulée ou déjà soldée'),
        ]
    )]
    public function pay(StoreInvoicePaymentRequest $request, Invoice $invoice): JsonResponse
    {
        $this->ensureInvoiceInScope($invoice, $request->user());
        abort_unless(
            in_array($request->user()?->role?->name, ['super-admin', 'direction-generale', 'directeur', 'caissier'], true),
            403,
            'Seuls les administrateurs et les caissiers peuvent encaisser une facture.'
        );
        abort_if($invoice->is_cancelled, 422, "Impossible d'encaisser une facture annulée.");
        abort_if($invoice->status === 'paid', 422, 'Cette facture est déjà soldée.');
        abort_if($invoice->validation_status !== Invoice::VALIDATION_VALIDATED, 422, "La facture doit être validée avant d'être encaissée.");
        // P23 : la caissière traite d'abord la preuve en attente (sinon double encaissement).
        abort_if($invoice->hasPendingPayment(), 422, Invoice::PENDING_PAYMENT_MESSAGE);

        $amount = round((float) $request->input('amount'), 2);
        if ($amount > $invoice->balance_due) {
            return response()->json([
                'message' => "Le montant dépasse le reste à payer ({$invoice->balance_due} FCFA).",
            ], 422);
        }

        // Une commande passée par le client lui-même sur le site doit être réglée
        // intégralement : pas d'avance possible sur ce canal (contrairement aux
        // ventes en agence, où un acompte peut être pris au comptoir).
        if ($invoice->source === 'client_self' && ($request->boolean('is_advance') || $amount < $invoice->balance_due)) {
            return response()->json([
                'message' => 'Une commande passée en ligne par le client doit être réglée intégralement, sans avance.',
            ], 422);
        }

        $requestedDate = $request->input('received_at') ?? $request->input('paid_at');
        $dateResolution = $this->dateService->resolveDate(
            $request->user(),
            $requestedDate,
            now()->toDateString(),
            $request->input('date_override_reason'),
            $invoice->agency_id,
        );
        $paidAt = $dateResolution['overridden']
            ? \Illuminate\Support\Carbon::parse($dateResolution['date'])->setTimeFrom(now())
            : null;

        $this->paymentService->applyPayment(
            invoice: $invoice,
            amount: $amount,
            method: $request->input('payment_method'),
            isAdvance: $request->boolean('is_advance', false),
            userId: $request->user()->id,
            treasuryAccountId: $request->input('treasury_account_id'),
            paidAt: $paidAt,
            receivedAt: $paidAt,
            reference: $request->input('transaction_reference'),
        );

        if ($dateResolution['overridden'] && $dateResolution['reason'] !== null) {
            $this->dateService->logOverride(
                'invoice',
                $invoice->id,
                $dateResolution['old_date'],
                $dateResolution['date'],
                $dateResolution['reason'],
                $invoice->agency_id,
            );
        }

        $this->logger->log(
            'paid',
            'invoice',
            $invoice->id,
            "Paiement de {$amount} FCFA ({$request->input('payment_method')}) sur la facture {$invoice->number}",
            agencyId: $invoice->agency_id,
        );

        return response()->json($invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency']));
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/validate',
        summary: 'Valider une facture en attente (entrée en comptabilité)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Facture validée'),
            new OA\Response(response: 422, description: 'Facture non en attente ou déjà validée'),
        ]
    )]
    public function validateInvoice(Request $request, Invoice $invoice): JsonResponse
    {
        $this->ensureInvoiceInScope($invoice, $request->user());
        // Caisse clôturée : la validation attend la réouverture (rien n'est modifié).
        app(\App\Services\CashClosingService::class)->assertAgencyOpen($invoice->agency_id);
        abort_if($invoice->validation_status === Invoice::VALIDATION_VALIDATED, 422, 'Cette facture est déjà validée.');
        abort_if($invoice->validation_status !== Invoice::VALIDATION_PENDING, 422, 'Seule une facture en attente peut être validée.');

        // Le caissier doit d'abord examiner et accepter les preuves de paiement
        // soumises (client en ligne / commercial) avant de valider.
        $proofs = $invoice->paymentProofs;
        if ($proofs->isNotEmpty() && ! $proofs->contains('status', PaymentProof::STATUS_ACCEPTED)) {
            abort(422, 'Une preuve de paiement en attente doit être examinée et acceptée avant la validation.');
        }

        // Toute vente faite par un commercial doit être justifiée par une preuve
        // de paiement acceptée : impossible de valider une facture sans preuve.
        if ($invoice->source === 'in_person' && $proofs->isEmpty()) {
            $seller = $invoice->seller;
            $sellerRole = $seller?->role?->name;

            if (in_array($sellerRole, User::COMMERCIAL_ROLES, true) || $invoice->commercial_id !== null) {
                abort(422, 'Une facture créée par un commercial doit être justifiée par une preuve de paiement avant validation.');
            }
        }

        $invoice->update([
            'validation_status' => Invoice::VALIDATION_VALIDATED,
            'validated_by' => auth()->id(),
            'validated_at' => now(),
            'rejection_reason' => null,
        ]);

        // Facture validée : les inscriptions en attente deviennent effectives.
        $this->enrollmentActivator->activateForInvoice($invoice);

        // L'avance annoncée par le commercial à la création n'a pas été encaissée
        // (il ne peut pas manier de caisse) : elle est appliquée maintenant, au
        // moment où un super-admin / caissier valide la facture.
        if ((float) ($invoice->declared_advance ?? 0) > 0 && (float) $invoice->amount_paid === 0.0) {
            // B11 : date de réception = dépôt de la preuve acceptée, sinon
            // création de la facture (l'avance a été annoncée à ce moment-là).
            $acceptedProof = $proofs->where('status', PaymentProof::STATUS_ACCEPTED)->sortBy('created_at')->first();

            $this->paymentService->applyPayment(
                invoice: $invoice,
                amount: (float) $invoice->declared_advance,
                method: $invoice->payment_type ?? 'cash',
                isAdvance: true,
                userId: auth()->id(),
                receivedAt: $acceptedProof?->created_at ?? $invoice->created_at,
                // P11 : numéro de transaction saisi avec la preuve.
                reference: ($acceptedProof ?? $proofs->sortByDesc('created_at')->first())?->reference,
            );
        }

        $this->logger->log('validated', 'invoice', $invoice->id, "Facture {$invoice->number} validée", agencyId: $invoice->agency_id);

        $this->sendStatusNotification($invoice);

        return response()->json($invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency']));
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/reject',
        summary: 'Rejeter une facture en attente (motif obligatoire)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['rejection_reason'],
                properties: [
                    new OA\Property(property: 'rejection_reason', type: 'string', description: 'Motif du rejet'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Facture rejetée'),
            new OA\Response(response: 422, description: 'Motif manquant ou facture non en attente'),
        ]
    )]
    public function reject(Request $request, Invoice $invoice): JsonResponse
    {
        $this->ensureInvoiceInScope($invoice, $request->user());
        abort_if($invoice->validation_status === Invoice::VALIDATION_REJECTED, 422, 'Cette facture est déjà rejetée.');
        abort_if($invoice->validation_status !== Invoice::VALIDATION_PENDING, 422, 'Seule une facture en attente peut être rejetée.');

        $reason = trim((string) $request->input('rejection_reason', ''));
        abort_if($reason === '', 422, 'La raison du rejet est obligatoire.');

        $invoice->update([
            'validation_status' => Invoice::VALIDATION_REJECTED,
            'validated_by' => auth()->id(),
            'validated_at' => now(),
            'rejection_reason' => $reason,
        ]);

        // Une preuve encore en attente devient caduque : la facture étant rejetée,
        // elle aussi est marquée rejetée pour éviter un état incohérent.
        $invoice->paymentProofs()
            ->where('status', PaymentProof::STATUS_PENDING)
            ->update([
                'status' => PaymentProof::STATUS_REJECTED,
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
                'notes' => 'Facture rejetée : '.$reason,
            ]);

        $this->logger->log('rejected', 'invoice', $invoice->id, "Facture {$invoice->number} rejetée : {$reason}", agencyId: $invoice->agency_id);

        $this->rejections->notify($invoice, $reason);

        // Souscription rejetée avant activation : le contrat en attente est résilié
        // pour permettre au client de souscrire de nouveau au package.
        $this->contracts->cancelPendingForInvoice($invoice, "Facture {$invoice->number} rejetée");

        // Inscription / souscription abandonnée : on annule l'inscription liée et
        // on supprime le client créé pour l'occasion s'il n'a aucune autre activité.
        $this->clientCleanup->cancelLinkedEnrollment($invoice);
        $this->clientCleanup->deleteClientIfCreatedForInvoice($invoice);

        return response()->json($invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency']));
    }

    #[OA\Post(
        path: '/api/invoices/{invoice}/cancel',
        summary: 'Annuler une facture (motif obligatoire, journalisé)',
        tags: ['Factures'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'invoice', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['cancellation_reason'],
                properties: [
                    new OA\Property(property: 'cancellation_reason', type: 'string', description: "Motif de l'annulation"),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Facture annulée'),
            new OA\Response(response: 422, description: 'Motif manquant'),
        ]
    )]
    public function cancel(Request $request, Invoice $invoice): JsonResponse
    {
        $user = $request->user();
        $this->ensureInvoiceInScope($invoice, $user);
        abort_if($invoice->is_cancelled, 422, 'Cette facture est déjà annulée.');

        // Un commercial peut annuler ses propres factures tant que rien n'a été
        // encaissé (motif facultatif). Dès qu'un versement existe, l'annulation
        // revient à la direction / aux responsables, avec un motif.
        $cancelsOwnUnpaid = false;
        if ($user->actsAsCommercial()) {
            $ownProfile = $user->commercialProfile;
            abort_if(! $ownProfile || $invoice->commercial_id !== $ownProfile->id, 403, 'Vous ne pouvez annuler que vos propres factures.');
            $cancelsOwnUnpaid = (float) $invoice->amount_paid <= 0;
            abort_if(! $cancelsOwnUnpaid, 422, 'Une facture encaissée ne peut plus être annulée par son commercial.');
        }

        // B8 : une annulation sans motif n'est pas traçable. Le motif reste
        // obligatoire, sauf pour le commercial qui annule sa facture non encaissée :
        // un motif par défaut garde la trace de qui a annulé et pourquoi.
        $reason = trim((string) $request->input('cancellation_reason', ''));

        if ($reason === '') {
            if (! $cancelsOwnUnpaid) {
                throw ValidationException::withMessages([
                    'cancellation_reason' => "Le motif de l'annulation est obligatoire.",
                ]);
            }

            $reason = 'Annulée par le commercial avant encaissement.';
        }

        $statusBefore = $invoice->status;

        $invoice->update(['cancelled_at' => now()]);
        $invoice->refreshStatus();
        $invoice->save();

        // Paiements, recettes comptables et commissions annulés avec la facture (B9).
        app(InvoiceCancellationService::class)->reverseFinancials($invoice, $user->id);

        $this->logger->log(
            'cancelled',
            'invoice',
            $invoice->id,
            "Facture {$invoice->number} annulée : {$reason}",
            oldValues: ['cancelled_at' => null, 'status' => $statusBefore],
            newValues: ['cancelled_at' => $invoice->cancelled_at?->toISOString(), 'status' => $invoice->status, 'cancellation_reason' => $reason],
            agencyId: $invoice->agency_id,
        );

        // Une facture de souscription annulée avant l'activation invalide la
        // souscription : on résilie le contrat encore en attente et sa prestation
        // pour que le client puisse souscrire de nouveau au même package.
        $this->contracts->cancelPendingForInvoice($invoice, "Facture {$invoice->number} annulée");

        // Inscription / souscription abandonnée : on annule l'inscription liée et
        // on supprime le client créé pour l'occasion s'il n'a aucune autre activité.
        $this->clientCleanup->cancelLinkedEnrollment($invoice);
        $this->clientCleanup->deleteClientIfCreatedForInvoice($invoice);

        return response()->json($invoice->fresh()->load(['items', 'payments', 'client', 'commercial', 'agency']));
    }

    private function applyPayment(Invoice $invoice, float $amount, string $method, bool $isAdvance, string $userId, ?\DateTimeInterface $paidAt = null, ?string $reference = null): void
    {
        $this->paymentService->applyPayment($invoice, $amount, $method, $isAdvance, $userId, paidAt: $paidAt, reference: $reference);
    }

    /**
     * Ajoute, sans changer la forme de la réponse, l'alerte T8.2 quand le même
     * client a déjà une facture du même montant sur les 7 derniers jours.
     */
    private function withDuplicateWarning(Invoice $invoice): array
    {
        $payload = $invoice->toArray();
        $warning = $this->duplicates->warning($invoice);

        if ($warning) {
            $payload['duplicate_warning'] = $warning;
        }

        return $payload;
    }

    /**
     * Notifie le client par email quand une de ses factures passe "validée" ou
     * "rejetée" (lien vers son espace client si FRONTEND_URL est configuré).
     */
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
