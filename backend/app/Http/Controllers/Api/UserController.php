<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Mail\AdminPasswordResetMail;
use App\Mail\UserWelcomeMail;
use App\Models\Commercial;
use App\Models\Department;
use App\Models\Trainer;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ChiefAssignmentService;
use App\Services\CommercialProfileService;
use App\Services\WelcomeEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class UserController extends Controller
{
    private const ALLOWED_WITH = ['role', 'assignments'];

    /**
     * Mot de passe attribué quand l'administrateur n'en fournit pas.
     * Il est transmis au nouvel utilisateur par email (UserWelcomeMail).
     */
    private const DEFAULT_PASSWORD = 'password';

    public function __construct(
        private readonly ActivityLogger $logger,
        private readonly WelcomeEmailService $welcomeEmailService,
        private readonly CommercialProfileService $commercialProfileService,
        private readonly ChiefAssignmentService $chiefAssignments,
    ) {}

    private function parseWith(Request $request): array
    {
        $with = $request->input('with');
        if (! $with) {
            return [];
        }
        $relations = array_map('trim', explode(',', $with));

        return array_intersect($relations, self::ALLOWED_WITH);
    }

    /**
     * Agences d'un utilisateur (même calcul que ScopeService::agencyIds,
     * mais [] au lieu de null quand il n'y en a aucune).
     */
    private function targetAgencyIds(User $target): array
    {
        $ids = DB::table('user_assignments')
            ->where('user_id', $target->id)
            ->pluck('agency_id')
            ->merge(
                DB::table('department_chiefs')
                    ->where('user_id', $target->id)
                    ->join('departments', 'departments.id', '=', 'department_chiefs.department_id')
                    ->pluck('departments.agency_id')
            )
            ->merge(
                DB::table('commercials')
                    ->where('user_id', $target->id)
                    ->whereNotNull('agency_id')
                    ->pluck('agency_id')
            );

        return $ids->filter()->unique()->values()->all();
    }

    /**
     * Hors direction : on ne modifie que les comptes de son périmètre
     * (toujours son propre compte).
     */
    private function assertInScope(User $actor, User $target): void
    {
        if (app(\App\Services\ScopeService::class)->isGlobal($actor)) {
            return;
        }
        if ($actor->id === $target->id) {
            return;
        }
        $actorAgencies = app(\App\Services\ScopeService::class)->agencyIds($actor) ?? [];
        abort_unless(
            count(array_intersect($actorAgencies, $this->targetAgencyIds($target))) > 0,
            403,
            "Vous n'êtes pas autorisé à gérer cet utilisateur (hors de votre périmètre)."
        );
    }

    /**
     * Hors direction : on ne rattache un compte qu'à une agence de son périmètre.
     */
    private function assertAgencyInScope(User $actor, ?string $agencyId): void
    {
        if (! $agencyId) {
            return;
        }
        $actorAgencies = app(\App\Services\ScopeService::class)->agencyIds($actor);
        abort_unless(
            $actorAgencies === null || in_array($agencyId, $actorAgencies, true),
            403,
            "Vous n'êtes pas autorisé à rattacher cet utilisateur à cette agence (hors de votre périmètre)."
        );
    }

    /**
     * Remplace le rattachement simple d'un compte par l'agence (et le
     * département) choisis. Les affectations de chef (agence ou département)
     * ne sont pas touchées : elles se gèrent depuis les écrans d'équipe.
     * La fiche commerciale suit l'agence, sinon le périmètre du commercial
     * (ScopeService lit commercials.agency_id) garderait l'ancienne.
     */
    private function syncAssignment(User $user, ?string $agencyId, ?string $departmentId): void
    {
        $user->assignments()
            ->wherePivot('is_primary', false)
            ->wherePivot('is_department_chief', false)
            ->detach();

        if ($agencyId && ! $user->assignments()->where('agencies.id', $agencyId)->exists()) {
            $user->assignments()->attach($agencyId, [
                'is_primary' => false,
                'is_department_chief' => false,
                'department_id' => $departmentId,
            ]);
        }

        DB::table('commercials')
            ->where('user_id', $user->id)
            ->update(['agency_id' => $agencyId, 'updated_at' => now()]);
        DB::table('trainers')
            ->where('user_id', $user->id)
            ->update(['agency_id' => $agencyId, 'updated_at' => now()]);
    }

    /**
     * Les fiches commercial / employé / formateur gardent une copie de
     * l'identité du compte (listes Employés, Commerciaux, Formateurs des pays
     * et agences) : on la réaligne après chaque modification.
     */
    private function syncProfiles(User $user): void
    {
        // Nom et prénom sont obligatoires sur les fiches : on ne les écrase
        // pas par un vide.
        $fields = array_filter([
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
        ], fn ($v) => filled($v)) + [
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => $user->is_active,
            'updated_at' => now(),
        ];

        DB::table('commercials')->where('user_id', $user->id)->update($fields);
        DB::table('trainers')->where('user_id', $user->id)->update($fields);
    }

    #[OA\Get(
        path: '/api/users/username-suggestion',
        summary: 'Proposer un nom d\'utilisateur libre à partir du prénom et du nom',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'first_name', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'last_name', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Nom d\'utilisateur proposé'),
        ]
    )]
    public function suggestUsername(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()?->role?->name, ['super-admin', 'direction-generale', 'directeur', 'responsable-agence', 'responsable-departement'], true), 403);

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
        ]);

        // « Jean-Marc Élé » + « N'Diaye » → « jeanmarc.ele.ndiaye » puis suffixe
        // numérique tant que le nom est déjà pris.
        $slug = fn (?string $v) => Str::of((string) $v)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '')->toString();
        $parts = array_filter([$slug($data['first_name'] ?? null), $slug($data['last_name'] ?? null)]);
        $base = Str::limit(implode('.', $parts), 90, '');

        if ($base === '') {
            return response()->json(['username' => null]);
        }

        $candidate = $base;
        // withTrashed : un compte supprimé garde son identifiant (contrainte d'unicité).
        for ($i = 2; User::withTrashed()->where('username', $candidate)->exists(); $i++) {
            $candidate = $base.$i;
        }

        return response()->json(['username' => $candidate]);
    }

    /**
     * P15 (retour client du 01/12) : « tout le monde doit pouvoir vendre ». Liste
     * des vendeurs possibles pour les sélecteurs « Vendeur » (vente, vente rapide,
     * inscription, souscription, package…) : tous les comptes actifs du staff,
     * toutes agences confondues, sauf le super-admin et les clients. Champs
     * minimaux (pas de périmètre : un chef d'agence voit aussi un vendeur venu
     * d'une autre agence, la vente inter-agences étant autorisée).
     */
    public function sellers(Request $request): JsonResponse
    {
        $search = mb_strtolower(trim((string) $request->input('search', '')));
        $limit = min(max((int) $request->input('per_page', 30), 1), 100);

        $users = User::query()
            ->with(['role:id,name', 'primaryAgency:id,name'])
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereNotIn('name', ['super-admin', 'client']))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where(fn ($w) => $w
                    ->whereRaw("LOWER(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(last_name, '') || ' ' || COALESCE(first_name, '')) LIKE ?", [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$like]));
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'username' => $u->username,
                'email' => $u->email,
                'role' => $u->role ? ['name' => $u->role->name] : null,
                'agency' => $u->primaryAgency->first()?->name,
            ])->values(),
        ]);
    }

    #[OA\Get(
        path: '/api/users',
        summary: 'Lister les utilisateurs (admin)',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', description: 'Recherche par nom/email/username', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'is_active', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 15)),
            new OA\Parameter(name: 'sort', in: 'query', schema: new OA\Schema(type: 'string', default: 'created_at')),
            new OA\Parameter(name: 'order', in: 'query', schema: new OA\Schema(type: 'string', default: 'desc')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Liste paginée des utilisateurs'),
        ]
    )]
    public function index(Request $request)
    {
        $defaultWith = ['role', 'assignments'];
        $with = array_unique(array_merge($defaultWith, $this->parseWith($request)));

        $user = $request->user();
        $users = User::with($with)
            ->whereHas('role', fn ($q) => $q->where('name', '!=', 'client'))
            // Les comptes super-admin ne sont visibles que d'un super-admin
            // (le directeur général ne voit pas le super-admin).
            ->when(! $user?->isSuperAdmin(), fn ($q) => $q->whereDoesntHave('role', fn ($r) => $r->where('name', 'super-admin')))
            ->when($request->search, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            })
            ->when($request->is_active !== null, function ($q) use ($request) {
                $q->where('is_active', $request->boolean('is_active'));
            })
            ->when($request->role, function ($q, $roleName) {
                $q->whereHas('role', fn ($rq) => $rq->where('name', $roleName));
            })
            ->when($request->role_id, fn ($q, $roleId) => $q->where('role_id', $roleId))
            // Rôles à écarter (ex. super-admin dans le sélecteur de vendeur).
            ->when($request->exclude_role, function ($q, $roles) {
                $q->whereHas('role', fn ($rq) => $rq->whereNotIn('name', explode(',', (string) $roles)));
            })
            ->when($request->agency_id, function ($q, $agencyId) {
                $q->whereHas('assignments', fn ($q) => $q->where('agency_id', $agencyId));
            })
            ->when($request->department_id, function ($q, $departmentId) {
                $q->whereHas('assignments', fn ($q) => $q->where('department_id', $departmentId));
            })
            // Vue d'un pays : comptes rattachés à une de ses agences, plus le
            // directeur de ce pays (rattaché au pays, pas à une agence).
            ->when($request->country_id, function ($q, $countryId) {
                $agencyIds = \App\Models\Agency::idsForCountry($countryId);
                $q->where(function ($q) use ($agencyIds, $countryId) {
                    $q->whereHas('assignments', fn ($q) => $q->whereIn('agency_id', $agencyIds))
                        ->orWhere(function ($q) use ($countryId) {
                            $q->where('country_id', $countryId)
                                ->whereHas('role', fn ($rq) => $rq->whereIn('name', ['direction-generale', 'directeur']));
                        });
                });
            })
            ->when($user?->role?->name === 'responsable-agence', function ($q) use ($user) {
                // Toutes les agences d'affectation (cohérent avec ScopeService
                // et CommercialController), pas seulement la primaire.
                $agencyIds = app(\App\Services\ScopeService::class)->agencyIds($user) ?? [];
                $q->whereHas('assignments', fn ($q) => $q->whereIn('agency_id', $agencyIds));
            })
            ->when($user?->role?->name === 'responsable-departement', function ($q) use ($user) {
                $deptIds = DB::table('department_chiefs')
                    ->where('user_id', $user->id)
                    ->pluck('department_id');
                $q->whereHas('assignments', fn ($q) => $q->whereIn('department_id', $deptIds));
            })
            ->orderBy($request->sort ?? 'created_at', $request->order ?? 'desc')
            ->paginate($request->per_page ?? 15);

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Le mot de passe est conservé en clair pour être transmis par email :
        // l'administrateur ne le saisit pas dans le formulaire de création.
        $plainPassword = (string) ($data['password'] ?? self::DEFAULT_PASSWORD);
        $data['password'] = Hash::make($plainPassword);
        $data['is_password_change_required'] = true;

        $creator = $request->user();

        $user = DB::transaction(function () use ($data, $creator) {
            $user = User::create($data);

            // Un responsable d'agence ne peut créer que des employés de ses agences :
            // on rattache automatiquement le nouvel employé à son agence primaire.
            if ($creator?->role?->name === 'responsable-agence') {
                $agencyId = DB::table('user_assignments')
                    ->where('user_id', $creator->id)
                    ->where('is_primary', true)
                    ->value('agency_id');

                if ($agencyId) {
                    $user->assignments()->attach($agencyId, [
                        'is_primary' => false,
                        'is_department_chief' => false,
                        'department_id' => null,
                    ]);
                }

                return $user;
            }

            // Un chef de département ne crée que des employés de son département :
            // rattachement automatique (département demandé s'il est le sien,
            // sinon son premier département).
            if ($creator?->role?->name === 'responsable-departement') {
                $chiefDeptIds = DB::table('department_chiefs')
                    ->where('user_id', $creator->id)
                    ->pluck('department_id');
                $departmentId = $data['department_id'] ?? null;
                if (! $departmentId || ! $chiefDeptIds->contains($departmentId)) {
                    $departmentId = $chiefDeptIds->first();
                }
                $agencyId = $departmentId
                    ? Department::where('id', $departmentId)->value('agency_id')
                    : null;

                if ($agencyId) {
                    $user->assignments()->attach($agencyId, [
                        'is_primary' => false,
                        'is_department_chief' => false,
                        'department_id' => $departmentId,
                    ]);
                }

                return $user;
            }

            // Super-admin / direction-générale : rattachement optionnel à une
            // agence et/ou un département fournis lors de la création.
            $agencyId = $data['agency_id'] ?? null;
            $departmentId = $data['department_id'] ?? null;

            // Si seul le département est renseigné, on en déduit l'agence.
            if ($departmentId && ! $agencyId) {
                $agencyId = Department::where('id', $departmentId)->value('agency_id');
            }

            if ($agencyId) {
                $user->assignments()->attach($agencyId, [
                    // is_primary désigne le CHEF d'agence, pas l'agence principale du
                    // compte : l'index unique partiel uq_agency_chief n'autorise qu'un
                    // seul is_primary par agence, et UserAssignmentController::assignChief
                    // démute le titulaire précédent. Le marquer ici hissait tout nouvel
                    // employé au rang de chef d'agence et faisait échouer la création
                    // (violation de clé unique) dès qu'un chef existait sur l'agence.
                    // Le rattachement simple suffit : le périmètre (ScopeService) et les
                    // listes du caissier lisent toutes les affectations, pas ce drapeau.
                    'is_primary' => false,
                    'is_department_chief' => false,
                    'department_id' => $departmentId,
                ]);
            }

            $roleName = $user->role?->name;
            if ($roleName === 'responsable-agence' && $agencyId) {
                $this->chiefAssignments->promoteToAgencyChief($user, $agencyId);
            } elseif ($roleName === 'responsable-departement' && $departmentId) {
                $this->chiefAssignments->promoteToDepartmentChief($user, $departmentId);
            }

            return $user;
        });

        // Un compte commercial doit disposer dès sa création de son profil
        // métier (table commercials) : sans lui, son tableau de bord reste vide
        // (« aucun profil commercial associé »).
        $this->commercialProfileService->ensureFor($user->fresh(), $data['agency_id'] ?? null);

        $this->logger->log(
            action: 'created',
            entityType: 'user',
            entityId: $user->id,
            description: "Utilisateur {$user->first_name} {$user->last_name} créé",
            newValues: ['email' => $user->email],
            request: $request,
        );

        $this->welcomeEmailService->send($user, $plainPassword);

        return (new UserResource($user->fresh()->load('role', 'assignments')))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/api/users/{user}',
        summary: 'Afficher un utilisateur',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Détail de l\'utilisateur', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Utilisateur non trouvé'),
        ]
    )]
    public function show(Request $request, User $user)
    {
        abort_if($user->role?->name === 'super-admin' && ! $request->user()?->isSuperAdmin(), 404);

        $with = array_unique(array_merge(['role', 'assignments.agency'], $this->parseWith($request)));

        return new UserResource($user->load($with));
    }

    /**
     * Fiche d'un utilisateur (retour du 03/12) : identité, ventes de la période
     * (factures dont il est le vendeur), factures qu'il a saisies pour d'autres,
     * et ses commissions. Même périmètre que la modification d'un compte.
     */
    public function overview(Request $request, User $user): JsonResponse
    {
        abort_if($user->role?->name === 'super-admin' && ! $request->user()?->isSuperAdmin(), 404);
        $this->assertInScope($request->user(), $user);

        // Sans période demandée : tout l'historique (comme la fiche commerciale).
        $hasPeriod = $request->filled('from') || $request->filled('to');
        $from = $hasPeriod ? \App\Support\Period::from($request, \App\Support\Period::businessToday()->startOfMonth()) : null;
        $to = $hasPeriod ? \App\Support\Period::to($request) : null;
        $inPeriod = fn ($q, string $column) => $hasPeriod ? $q->whereBetween($column, [$from, $to]) : $q;

        $user->load(['role', 'assignments']);
        $commercialProfiles = \App\Models\Commercial::withTrashed()->with('agency:id,name')->where('user_id', $user->id)->get();
        $commercialIds = $commercialProfiles->pluck('id')->all();
        $profile = $commercialProfiles->firstWhere('deleted_at', null) ?? $commercialProfiles->first();
        $sellerProfileIds = \App\Models\SellerProfile::where('user_id', $user->id)->pluck('id')->all();

        // Ventes : il est le vendeur (fiche commerciale ou compte désigné).
        $sales = fn () => \App\Models\Invoice::query()->where(function ($q) use ($user, $commercialIds) {
            $q->where('seller_user_id', $user->id)
                ->when($commercialIds !== [], fn ($w) => $w->orWhereIn('commercial_id', $commercialIds));
        });
        $periodSales = $inPeriod($sales(), 'invoice_date');

        $validated = (clone $periodSales)->whereNull('cancelled_at')->where('validation_status', \App\Models\Invoice::VALIDATION_VALIDATED);
        $invoiceRow = fn (\App\Models\Invoice $i) => [
            'id' => $i->id,
            'number' => $i->number,
            'invoice_date' => $i->invoice_date?->toDateString(),
            'client' => $i->client_label,
            'agency' => $i->agency?->name,
            'total_amount' => (float) $i->total_amount,
            'amount_paid' => (float) $i->amount_paid,
            'status' => $i->status,
            'validation_status' => $i->validation_status,
            'cancelled' => $i->cancelled_at !== null,
            'currency_code' => $i->currency_code,
        ];

        $commissions = \App\Models\CommissionEntry::query()->where(function ($q) use ($user, $commercialIds, $sellerProfileIds) {
            $q->where('beneficiary_user_id', $user->id)
                ->when($commercialIds !== [], fn ($w) => $w->orWhereIn('beneficiary_commercial_id', $commercialIds))
                ->when($sellerProfileIds !== [], fn ($w) => $w->orWhereIn('seller_profile_id', $sellerProfileIds));
        });
        $commissions = $inPeriod($commissions, 'created_at');

        // Listes paginées (10 par page), chacune avec son numéro de page.
        $page = fn ($query, string $param, callable $row) => (function () use ($query, $param, $row, $request) {
            $p = $query->paginate(10, ['*'], $param, max(1, (int) $request->query($param, 1)));

            return [
                'data' => collect($p->items())->map($row)->values(),
                'meta' => ['current_page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $p->perPage(), 'total' => $p->total()],
            ];
        })();
        $commissionRow = fn ($c) => [
            'id' => $c->id,
            'date' => $c->created_at?->toDateString(),
            'invoice' => $c->invoice?->number,
            'category' => $c->category,
            'base_amount' => (float) $c->base_amount,
            'amount' => (float) $c->amount,
            'status' => $c->status,
        ];

        $validatedIds = (clone $validated)->select('id');
        $servicesSold = \Illuminate\Support\Facades\DB::table('invoice_items')
            ->whereIn('invoice_id', $validatedIds)
            ->selectRaw("coalesce(label, '') as label, sum(quantity) as quantity, sum(line_total) as total")
            ->groupBy('label')->orderByDesc('total')->limit(50)->get()
            ->map(fn ($r) => ['label' => $r->label, 'quantity' => (float) $r->quantity, 'total' => (float) $r->total]);

        $month = \Illuminate\Support\Facades\DB::getDriverName() === 'pgsql' ? "to_char(invoice_date, 'YYYY-MM')" : "strftime('%Y-%m', invoice_date)";
        $monthly = (clone $validated)->toBase()->selectRaw("$month as month, count(*) as count, sum(total_amount) as total")
            ->groupByRaw($month)->orderByRaw($month)->get()
            ->map(fn ($r) => ['month' => $r->month, 'count' => (int) $r->count, 'total' => (float) $r->total]);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role?->name,
                'agencies' => $user->assignments->pluck('name')
                    ->merge($commercialProfiles->pluck('agency.name'))->filter()->unique()->values(),
                'is_active' => (bool) $user->is_active,
                'two_factor_enabled' => (bool) $user->two_factor_enabled,
                'last_login_at' => $user->last_login_at?->toISOString(),
                'created_at' => $user->created_at?->toISOString(),
            ],
            'period' => $hasPeriod ? ['from' => $from->toDateString(), 'to' => $to->toDateString()] : null,
            // Fiche commerciale liée : prospects, points, réglage de commission.
            'commercial' => $profile ? [
                'id' => $profile->id,
                'agency' => $profile->agency?->name,
                'points_balance' => (int) $profile->points_balance,
                'is_active' => (bool) $profile->is_active && $profile->deleted_at === null,
            ] : null,
            'services_sold' => $servicesSold->values(),
            'monthly' => $monthly->values(),
            'sales' => [
                'count' => (clone $validated)->count(),
                'revenue' => (float) (clone $validated)->sum('total_amount'),
                'collected' => (float) (clone $validated)->sum('amount_paid'),
                'pending_validation' => (clone $periodSales)->whereNull('cancelled_at')->where('validation_status', \App\Models\Invoice::VALIDATION_PENDING)->count(),
                'cancelled' => (clone $periodSales)->whereNotNull('cancelled_at')->count(),
            ],
            'sales_invoices' => $page((clone $periodSales)->with('agency:id,name')->orderByDesc('invoice_date')->orderByDesc('created_at'), 'sales_page', $invoiceRow),
            // Factures qu'il a saisies pour un autre vendeur (caissière, chef…).
            'created_invoices' => $page(\App\Models\Invoice::query()->with('agency:id,name')
                ->where('created_by', $user->id)
                ->when($hasPeriod, fn ($q) => $q->whereBetween('invoice_date', [$from, $to]))
                ->whereNotIn('id', (clone $periodSales)->select('id'))
                ->orderByDesc('invoice_date')->orderByDesc('created_at'), 'created_page', $invoiceRow),
            'commissions' => [
                'total' => (float) (clone $commissions)->where('status', '!=', 'cancelled')->sum('amount'),
                'by_status' => (clone $commissions)->selectRaw('status, count(*) as count, sum(amount) as amount')->groupBy('status')->get()
                    ->mapWithKeys(fn ($r) => [$r->status => ['count' => (int) $r->count, 'amount' => (float) $r->amount]]),
                'entries' => $page((clone $commissions)->with('invoice:id,number')->orderByDesc('created_at')->orderByDesc('id'), 'commissions_page', $commissionRow),
            ],
        ]);
    }

    #[OA\Put(
        path: '/api/users/{user}',
        summary: 'Modifier un utilisateur',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'username', type: 'string'),
                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                    new OA\Property(property: 'first_name', type: 'string'),
                    new OA\Property(property: 'last_name', type: 'string'),
                    new OA\Property(property: 'phone', type: 'string'),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'role_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'password', type: 'string', format: 'password'),
                    new OA\Property(property: 'password_confirmation', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Utilisateur modifié', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 422, description: 'Erreur de validation'),
        ]
    )]
    public function update(UpdateUserRequest $request, User $user)
    {
        $validated = $request->validated();

        $this->assertInScope($request->user(), $user);

        $oldRoleId = $user->role_id;

        // Rattachement : traité à part (table user_assignments), et seulement
        // quand le formulaire envoie explicitement la clé agency_id.
        $assignmentChanged = array_key_exists('agency_id', $validated);
        $newAgencyId = $validated['agency_id'] ?? null;
        $newDepartmentId = $validated['department_id'] ?? null;
        unset($validated['agency_id'], $validated['department_id']);

        if ($assignmentChanged) {
            if ($newDepartmentId && ! $newAgencyId) {
                $newAgencyId = Department::where('id', $newDepartmentId)->value('agency_id');
            }
            $this->assertAgencyInScope($request->user(), $newAgencyId);
        }

        if (isset($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        }

        DB::transaction(function () use ($user, $validated, $assignmentChanged, $newAgencyId, $newDepartmentId) {
            $user->update($validated);

            if ($assignmentChanged) {
                $this->syncAssignment($user, $newAgencyId, $newDepartmentId);
            }

            $updatedRoleName = $user->fresh()?->role?->name;
            if ($updatedRoleName === 'responsable-agence') {
                $targetAgencyId = $assignmentChanged
                    ? $newAgencyId
                    : DB::table('user_assignments')->where('user_id', $user->id)->value('agency_id');
                if ($targetAgencyId) {
                    $this->chiefAssignments->promoteToAgencyChief($user, $targetAgencyId);
                }
            } elseif ($updatedRoleName === 'responsable-departement') {
                $targetDeptId = $assignmentChanged
                    ? $newDepartmentId
                    : DB::table('user_assignments')->where('user_id', $user->id)->whereNotNull('department_id')->value('department_id');
                if ($targetDeptId) {
                    $this->chiefAssignments->promoteToDepartmentChief($user, $targetDeptId);
                }
            }

            $this->syncProfiles($user);
        });

        // Promotion d'un employé existant vers le rôle commercial : son profil
        // métier est créé au passage pour éviter le dashboard vide. La relation
        // « role » doit être rechargée : elle pointe encore vers l'ancien rôle
        // après le update().
        $newRoleName = $user->fresh()?->role?->name;
        if ($newRoleName === 'commercial' && $oldRoleId !== $user->role_id) {
            $this->commercialProfileService->ensureFor($user->fresh());
        }

        $this->logger->log(
            action: isset($validated['role_id']) && (string) $validated['role_id'] !== (string) $oldRoleId ? 'role_changed' : 'updated',
            entityType: 'user',
            entityId: $user->id,
            description: "Utilisateur {$user->first_name} {$user->last_name} modifié",
            oldValues: isset($validated['role_id']) ? ['role_id' => $oldRoleId] : null,
            newValues: isset($validated['role_id']) ? ['role_id' => $validated['role_id']] : $user->getChanges(),
            request: $request,
        );

        return new UserResource($user->fresh()->load('role', 'assignments'));
    }

    /**
     * Réinitialise le mot de passe d'un utilisateur à la demande d'un
     * administrateur : un mot de passe provisoire est généré puis transmis par
     * email. Les liens de réinitialisation en cours sont invalidés et les
     * sessions actives révoquées, l'ancien mot de passe ne devant plus servir.
     */
    #[OA\Post(
        path: '/api/users/{user}/reset-password',
        summary: 'Réinitialiser le mot de passe d\'un utilisateur',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Mot de passe réinitialisé, le nouveau mot de passe a été envoyé par email'),
            new OA\Response(response: 403, description: 'Rôle non autorisé'),
        ]
    )]
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $actorRole = $actor?->role?->name;

        if (in_array($actorRole, ['super-admin', 'direction-generale', 'directeur'], true)) {
            // La direction ne peut pas réinitialiser un super-administrateur.
            abort_if($user->role?->name === 'super-admin' && $actorRole !== 'super-admin', 403, 'Vous ne pouvez pas réinitialiser le mot de passe d\'un super-administrateur.');
        } elseif (in_array($actorRole, ['responsable-agence', 'responsable-departement'], true)) {
            // Les chefs réinitialisent les comptes non-admin de leur périmètre.
            abort_if(in_array($user->role?->name, ['super-admin', 'direction-generale', 'directeur'], true), 403, 'Vous ne pouvez pas réinitialiser le mot de passe de ce compte.');
            $this->assertInScope($actor, $user);
        } else {
            abort(403, 'Vous n\'êtes pas autorisé à réinitialiser un mot de passe.');
        }

        $plainPassword = Str::password(16);

        $user->update([
            'password' => Hash::make($plainPassword),
            'is_password_change_required' => true,
        ]);

        // Les demandes de réinitialisation et les sessions précédentes ne
        // doivent plus donner accès au compte.
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->tokens()->delete();

        $this->logger->log(
            action: 'password_reset',
            entityType: 'user',
            entityId: $user->id,
            description: "Mot de passe de {$user->first_name} {$user->last_name} réinitialisé par un administrateur",
            request: $request,
        );

        $this->sendAdminPasswordResetEmail($user, $plainPassword);

        return response()->json([
            'message' => 'Mot de passe réinitialisé. Un email avec les nouveaux accès a été envoyé à l\'utilisateur.',
        ]);
    }

    private function sendAdminPasswordResetEmail(User $user, string $plainPassword): void
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

        try {
            Mail::to($user->email)->send(new AdminPasswordResetMail(
                user: $user->loadMissing('role'),
                plainPassword: $plainPassword,
                loginUrl: $frontendUrl !== '' ? $frontendUrl.'/login' : null,
            ));
        } catch (\Throwable $e) {
            Log::error("Échec de l'envoi de l'email de réinitialisation à l'utilisateur {$user->id} : ".$e->getMessage());
        }
    }

    #[OA\Delete(
        path: '/api/users/{user}',
        summary: 'Supprimer un utilisateur',
        tags: ['Utilisateurs'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Utilisateur supprimé'),
            new OA\Response(response: 403, description: 'Impossible de supprimer un super administrateur'),
        ]
    )]
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas supprimer votre propre compte.',
            ], 422);
        }

        $this->assertInScope($request->user(), $user);

        // Les chefs ne suppriment ni la direction ni un super-admin.
        if (in_array($request->user()?->role?->name, ['responsable-agence', 'responsable-departement'], true)
            && in_array($user->role?->name, ['super-admin', 'direction-generale', 'directeur'], true)) {
            return response()->json([
                'message' => 'Vous ne pouvez pas supprimer ce compte.',
            ], 403);
        }

        if ($user->role?->name === 'super-admin') {
            $superAdminCount = User::where('role_id', $user->role_id)->count();
            if ($superAdminCount <= 1) {
                return response()->json([
                    'message' => 'Impossible de supprimer le dernier super-administrateur.',
                ], 422);
            }
        }

        DB::transaction(function () use ($user) {
            // Sans cela, la clé étrangère (nullOnDelete) détache seulement les
            // fiches commercial / employé / formateur : elles restaient actives
            // dans les listes des pays et agences. On les archive (soft delete)
            // car factures et commissions y font encore référence.
            Commercial::where('user_id', $user->id)->update(['is_active' => false]);
            Commercial::where('user_id', $user->id)->delete();
            Trainer::where('user_id', $user->id)->update(['is_active' => false]);
            Trainer::where('user_id', $user->id)->delete();

            // Libère l'email et l'identifiant : sinon impossible de recréer le compte.
            $user->softDeleteAccount();
        });

        $this->logger->log(
            action: 'deleted',
            entityType: 'user',
            entityId: $user->id,
            description: "Utilisateur {$user->first_name} {$user->last_name} supprimé",
            request: $request,
        );

        return response()->json(null, 204);
    }
}
