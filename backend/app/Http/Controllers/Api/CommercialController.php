<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AdjustPointsRequest;
use App\Http\Requests\Api\StoreCommercialRequest;
use App\Http\Requests\Api\UpdateCommercialRequest;
use App\Models\Commercial;
use App\Models\CommercialPoint;
use App\Models\CommissionEntry;
use App\Models\CommissionPayment;
use App\Models\CommissionRule;
use App\Models\FormationEnrollment;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Trainer;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class CommercialController extends Controller
{
    /**
     * Rôles considérés comme « employés » (annuaire RH) : tous sauf
     * formateur, commercial et client. Ces comptes apparaissent dans le
     * menu Employés avec un profil (points, primes) créé à la volée.
     */
    private const EMPLOYEE_ROLES = [
        'caissier',
        'comptable',
        'community-manager',
        'responsable-departement',
        'responsable-agence',
        'direction-generale', 'directeur',
        'super-admin',
    ];

    public function __construct(
        private readonly ActivityLogger $activityLogger,
    ) {}

    private function scopeByRole(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if (in_array($user->role?->name, ['super-admin', 'direction-generale', 'directeur'], true)) {
            return $query;
        }

        if ($user->role?->name === 'responsable-agence') {
            $agencyIds = DB::table('user_assignments')
                ->where('user_id', $user->id)
                ->pluck('agency_id');

            return $query->whereIn('agency_id', $agencyIds);
        }

        if ($user->actsAsCommercial() && $user->commercialProfile) {
            return $query->whereKey($user->commercialProfile->id);
        }

        return $query->whereRaw('1 = 0');
    }

    private function defaultKind(Request $request): string
    {
        return $request->is('api/employees*') ? 'employe' : 'commercial';
    }

    #[OA\Get(
        path: '/api/commercials',
        summary: 'Lister les commerciaux',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Liste paginée des commerciaux'),
        ]
    )]
    public function index(Request $request)
    {
        $commercialsQuery = Commercial::with('agency', 'user:id,email,first_name,last_name,is_active')
            ->when($request->search, function ($q, $search) {
                $q->where(function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->kind($request->input('kind', $this->defaultKind($request)))
            ->when($request->agency_id, fn ($q, $agencyId) => $q->where('agency_id', $agencyId))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->linked === 'true', fn ($q) => $q->whereNotNull('user_id'))
            ->when($request->linked === 'false', fn ($q) => $q->whereNull('user_id'))
            ->when($request->user(), fn ($q) => $this->scopeByRole($q, $request->user()));

        $perPage = min((int) $request->input('per_page', 15), 100);
        $page = max((int) $request->input('page', 1), 1);

        // La liste Employés agrège aussi les formateurs (annuaire RH unifié).
        if ($request->input('kind', $this->defaultKind($request)) === 'employe' && $request->boolean('include_trainers')) {
            return response()->json($this->mergeTrainers($request, $commercialsQuery, $perPage, $page));
        }

        $paginator = $commercialsQuery->orderBy('last_name')->paginate($perPage, ['*'], 'page', $page);
        $this->flagRuleCommissions($paginator->getCollection());

        return response()->json($this->paginatorPayload($paginator));
    }

    /**
     * Dès qu'une règle de commission active est attribuée au rôle du compte,
     * elle remplace le taux de la fiche (cf. RoleCommissionService) : la liste
     * l'indique au lieu d'afficher un taux par défaut qui ne s'applique plus.
     */
    private function flagRuleCommissions($commercials): void
    {
        $roleIds = DB::table('commission_rule_role')
            ->join('commission_rules', 'commission_rules.rule_group_id', '=', 'commission_rule_role.rule_group_id')
            ->whereIn('commission_rules.id', CommissionRule::query()
                ->active()
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->toDateString()))
                ->select('id'))
            ->distinct()
            ->pluck('commission_rule_role.role_id')
            ->all();

        $userRoles = User::whereIn('id', $commercials->pluck('user_id')->filter())->pluck('role_id', 'id');

        $commercials->each(fn (Commercial $commercial) => $commercial->setAttribute(
            'commission_by_rules',
            $commercial->user_id !== null && in_array($userRoles[$commercial->user_id] ?? null, $roleIds, true),
        ));
    }

    /**
     * Agrège les employés (commerciaux kind=employe) et les formateurs du
     * périmètre dans une liste unique paginée, triée par nom. Les formateurs
     * sont mappés dans la forme « commercial » avec le drapeau is_trainer=true.
     */
    private function mergeTrainers(Request $request, $commercialsQuery, int $perPage, int $page): array
    {
        // Les utilisateurs « formateur » du périmètre obtiennent leur profil à la volée.
        app(TrainerController::class)->syncUserTrainers($request, $request->agency_id);
        // Idem pour caissier/comptable : annuaire RH unifié, tout utilisateur non
        // commercial et non dirigeant (super-admin/direction-generale) doit apparaître
        // dans les Employés, avec un profil (points, primes) créé à la première visite.
        $this->syncUserEmployees($request, $request->agency_id);

        $commercials = $commercialsQuery->orderBy('last_name')->get()
            ->map(fn (Commercial $commercial) => array_merge($commercial->toArray(), ['is_trainer' => false]));

        $agencyScope = $this->trainerAgencyScope($request);

        $trainers = Trainer::query()
            ->with('agency:id,name', 'user:id,email,first_name,last_name,is_active')
            ->withCount('sessions')
            ->when($request->search, function ($q, $search) {
                $terms = preg_split('/\s+/', trim($search));

                foreach ($terms as $term) {
                    $q->where(function ($sq) use ($term) {
                        $sq->where('first_name', 'ilike', "%{$term}%")
                            ->orWhere('last_name', 'ilike', "%{$term}%")
                            ->orWhere('email', 'ilike', "%{$term}%")
                            ->orWhere('phone', 'ilike', "%{$term}%");
                    });
                }
            })
            ->when($request->agency_id, fn ($q, $v) => $q->where('agency_id', $v))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->linked === 'true', fn ($q) => $q->whereNotNull('user_id'))
            ->when($request->linked === 'false', fn ($q) => $q->whereNull('user_id'))
            ->when($agencyScope !== null, fn ($q) => $q->whereIn('agency_id', $agencyScope))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->map(fn (Trainer $trainer) => [
                'id' => $trainer->id,
                'user_id' => $trainer->user_id,
                'agency_id' => $trainer->agency_id,
                'kind' => 'formateur',
                'first_name' => $trainer->first_name,
                'last_name' => $trainer->last_name,
                'email' => $trainer->email,
                'phone' => $trainer->phone,
                'commission_type' => 'none',
                'commission_value' => null,
                'points_balance' => (int) $trainer->points_balance,
                'is_active' => (bool) $trainer->is_active,
                'is_trainer' => true,
                'sessions_count' => $trainer->sessions_count ?? 0,
                'agency' => $trainer->agency ? ['id' => $trainer->agency->id, 'name' => $trainer->agency->name] : null,
                'user' => $trainer->user ? [
                    'id' => $trainer->user->id,
                    'email' => $trainer->user->email,
                    'first_name' => $trainer->user->first_name,
                    'last_name' => $trainer->user->last_name,
                    'is_active' => (bool) $trainer->user->is_active,
                ] : null,
                'created_at' => $trainer->created_at?->toISOString(),
                'updated_at' => $trainer->updated_at?->toISOString(),
            ]);

        $merged = $commercials
            ->concat($trainers)
            ->sortBy(fn ($row) => strtolower(trim(($row['last_name'] ?? '').' '.($row['first_name'] ?? ''))))
            ->values();

        $total = $merged->count();
        $lastPage = max((int) ceil($total / $perPage), 1);

        return [
            'data' => $merged->slice(($page - 1) * $perPage, $perPage)->values(),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
            'links' => [
                'first' => $this->pageUrl($request, 1),
                'last' => $this->pageUrl($request, $lastPage),
                'prev' => $page > 1 ? $this->pageUrl($request, $page - 1) : null,
                'next' => $page < $lastPage ? $this->pageUrl($request, $page + 1) : null,
            ],
        ];
    }

    /**
     * Crée à la volée un profil Commercial (kind=employe) pour tous les comptes
     * « non formateur / non commercial » du périmètre qui n'en ont pas encore —
     * même logique que syncUserTrainers pour les formateurs. Sans ce profil,
     * ces employés n'apparaissent pas dans le menu Employés et ne peuvent pas
     * être crédités en points lors d'une vente de guichet.
     */
    private function syncUserEmployees(Request $request, ?string $agencyId): void
    {
        $roleIds = DB::table('roles')->whereIn('name', self::EMPLOYEE_ROLES)->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        $usersQuery = DB::table('users')
            ->join('user_assignments', 'user_assignments.user_id', '=', 'users.id')
            ->whereIn('users.role_id', $roleIds)
            ->whereNotIn('users.id', function ($q) {
                $q->select('user_id')->from('commercials')->whereNotNull('user_id');
            })
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.email', 'users.phone', 'users.is_active', 'user_assignments.agency_id');

        if ($agencyId) {
            $usersQuery->where('user_assignments.agency_id', $agencyId);
        } else {
            $agencyScope = $this->trainerAgencyScope($request);

            if ($agencyScope !== null) {
                $usersQuery->whereIn('user_assignments.agency_id', $agencyScope);
            }
        }

        foreach ($usersQuery->get()->unique('id') as $user) {
            $now = now();

            DB::table('commercials')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'agency_id' => $user->agency_id,
                'kind' => 'employe',
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'points_balance' => 0,
                'is_active' => $user->is_active,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Périmètre d'agences appliqué aux formateurs pour un rôle donné.
     * Null signifie « toutes les agences ».
     */
    private function trainerAgencyScope(Request $request): ?array
    {
        $user = $request->user();

        if (! $user || in_array($user->role?->name, ['super-admin', 'direction-generale', 'directeur'], true)) {
            return $user ? null : [];
        }

        if ($user->role?->name === 'responsable-agence') {
            return DB::table('user_assignments')
                ->where('user_id', $user->id)
                ->pluck('agency_id')
                ->all();
        }

        return [];
    }

    private function paginatorPayload($paginator): array
    {
        return [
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
        ];
    }

    private function pageUrl(Request $request, int $page): string
    {
        return $request->url().'?'.http_build_query(array_merge($request->query(), ['page' => $page]));
    }

    #[OA\Post(
        path: '/api/commercials',
        summary: 'Créer un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Commercial créé'),
            new OA\Response(response: 422, description: 'Erreur de validation'),
        ]
    )]
    public function store(StoreCommercialRequest $request): JsonResponse
    {
        $data = $request->validated();

        // P16 : si aucun user_id n'est fourni mais qu'un utilisateur existe déjà
        // avec cet e-mail, lier sa fiche ou refuser s'il en a déjà une.
        if (empty($data['user_id']) && ! empty($data['email'])) {
            $normalizedEmail = mb_strtolower(trim((string) $data['email']));
            $matchingUser = \App\Models\User::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                ->first();

            if ($matchingUser) {
                if (Commercial::withTrashed()->where('user_id', $matchingUser->id)->exists()) {
                    return response()->json([
                        'message' => 'Un compte utilisateur avec cet e-mail possède déjà une fiche vendeur.',
                        'errors' => ['email' => ['Un compte utilisateur avec cet e-mail possède déjà une fiche vendeur.']],
                    ], 422);
                }
                $data['user_id'] = $matchingUser->id;
            }
        }

        // Commission par défaut (20 % commercial, 10 % employé) si non précisée.
        $kind = $data['kind'] ?? 'commercial';
        $data['commission_type'] ??= $kind === 'employe'
            ? 'percent'
            : Setting::get('default_commission_type', 'percent');
        if (! array_key_exists('commission_value', $data) || $data['commission_value'] === null) {
            $data['commission_value'] = $kind === 'employe'
                ? Setting::get('default_employee_commission_value', 10)
                : Setting::get('default_commission_value', 20);
        }

        $commercial = DB::transaction(function () use ($data, $request) {
            $commercial = Commercial::create($data);

            $this->activityLogger->log(
                action: 'created',
                entityType: 'commercial',
                entityId: $commercial->id,
                description: "Commercial {$commercial->full_name} créé",
                newValues: ['email' => $commercial->email],
                request: $request,
            );

            return $commercial;
        });

        return response()->json($commercial->fresh()->load('agency', 'user'), 201);
    }

    #[OA\Get(
        path: '/api/commercials/{commercial}',
        summary: 'Afficher un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'commercial', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Détail du commercial'),
            new OA\Response(response: 404, description: 'Commercial non trouvé'),
        ]
    )]
    public function show(Request $request, Commercial $commercial): JsonResponse
    {
        $this->scopeByRole(Commercial::whereKey($commercial->id), $request->user())->firstOrFail();

        $commercial->load([
            'agency',
            'user',
            'points' => fn ($q) => $q->orderByDesc('created_at')->limit(50),
            'prospects' => fn ($q) => $q->orderByDesc('created_at'),
            'commissionPayments' => fn ($q) => $q->with('invoice')->orderByDesc('created_at'),
        ]);

        return response()->json($commercial);
    }

    #[OA\Put(
        path: '/api/commercials/{commercial}',
        summary: 'Modifier un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'commercial', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Commercial modifié'),
            new OA\Response(response: 422, description: 'Erreur de validation'),
        ]
    )]
    public function update(UpdateCommercialRequest $request, Commercial $commercial): JsonResponse
    {
        $this->scopeByRole(Commercial::whereKey($commercial->id), $request->user())->firstOrFail();

        $oldValues = $commercial->only([
            'user_id', 'agency_id', 'first_name', 'last_name', 'email',
            'phone', 'commission_type', 'commission_value', 'is_active',
        ]);

        $commercial->update($request->validated());

        $this->activityLogger->log(
            action: 'updated',
            entityType: 'commercial',
            entityId: $commercial->id,
            description: "Commercial {$commercial->full_name} modifié",
            oldValues: $oldValues,
            newValues: $commercial->only([
                'user_id', 'agency_id', 'first_name', 'last_name', 'email',
                'phone', 'commission_type', 'commission_value', 'is_active',
            ]),
            request: $request,
        );

        return response()->json($commercial->fresh()->load('agency', 'user'));
    }

    #[OA\Delete(
        path: '/api/commercials/{commercial}',
        summary: 'Supprimer un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'commercial', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Commercial supprimé'),
        ]
    )]
    public function destroy(Request $request, Commercial $commercial): JsonResponse
    {
        $this->scopeByRole(Commercial::whereKey($commercial->id), $request->user())->firstOrFail();

        $name = $commercial->full_name;

        $commercial->delete();

        $this->activityLogger->log(
            action: 'deleted',
            entityType: 'commercial',
            entityId: $commercial->id,
            description: "Commercial {$name} supprimé",
            request: $request,
        );

        return response()->json(null, 204);
    }

    #[OA\Get(
        path: '/api/commercials/available-users',
        summary: 'Utilisateurs de rôle commercial non encore liés à un profil',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Liste des utilisateurs disponibles'),
        ]
    )]
    public function availableUsers(Request $request): JsonResponse
    {
        $linkedIds = Commercial::pluck('user_id')->filter();

        // Employés : tous les rôles hors formateur/commercial/client.
        $roles = $this->defaultKind($request) === 'employe' ? self::EMPLOYEE_ROLES : ['commercial'];

        $users = User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('name', $roles))
            ->when($linkedIds->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $linkedIds))
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'email', 'is_active']);

        return response()->json($users);
    }

    #[OA\Post(
        path: '/api/commercials/{commercial}/points',
        summary: 'Ajuster manuellement les points d\'un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'commercial', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Points ajustés'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function adjustPoints(AdjustPointsRequest $request, Commercial $commercial): JsonResponse
    {
        $role = $request->user()?->role?->name;
        if (! in_array($role, ['super-admin', 'direction-generale', 'directeur'], true)) {
            // Chefs : uniquement les commerciaux de leur périmètre.
            if (! in_array($role, ['responsable-agence', 'responsable-departement'], true)) {
                return response()->json(['message' => 'Action non autorisée.'], 403);
            }
            $scopeIds = app(\App\Services\ScopeService::class)->agencyIds($request->user()) ?? [];
            if (! $commercial->agency_id || ! in_array($commercial->agency_id, $scopeIds, true)) {
                return response()->json(['message' => 'Action non autorisée.'], 403);
            }
        }

        DB::transaction(function () use ($request, $commercial) {
            CommercialPoint::create([
                'commercial_id' => $commercial->id,
                'points' => $request->integer('points'),
                'reason' => 'adjustment',
                'created_by' => $request->user()->id,
            ]);

            $commercial->increment('points_balance', $request->integer('points'));
        });

        $this->activityLogger->log(
            action: 'points_adjusted',
            entityType: 'commercial',
            entityId: $commercial->id,
            description: "Ajustement de {$request->integer('points')} points pour {$commercial->full_name}",
            request: $request,
        );

        return response()->json([
            'message' => 'Points ajustés avec succès.',
            'points_balance' => $commercial->fresh()->points_balance,
        ]);
    }

    #[OA\Get(
        path: '/api/commercials/ranking',
        summary: 'Classement des commerciaux (points, CA, ventes, commissions)',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classement'),
        ]
    )]
    public function ranking(Request $request): JsonResponse
    {
        $from = $request->date('from');
        $to = $request->date('to');

        // CA d'un commercial = ses factures validées (payées ou non), cf. FinancialMetricsService.
        // Filtre agence = agence de la FACTURE (vente inter-agences, B16) : une
        // commerciale d'Abidjan qui vend à Douala apparaît dans le classement de Douala.
        $agencyFilter = $request->agency_id;
        $paidFilter = fn ($q) => $q->whereNull('cancelled_at')
            ->where('validation_status', Invoice::VALIDATION_VALIDATED)
            ->when($agencyFilter, fn ($q, $v) => $q->where('agency_id', $v))
            ->when($from, fn ($q) => $q->whereDate('invoice_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('invoice_date', '<=', $to));

        $commercials = $this->scopeByRole(Commercial::query(), $request->user())
            ->kind($request->input('kind', $this->defaultKind($request)))
            ->when($agencyFilter, fn ($q, $v) => $q->where(fn ($w) => $w->where('agency_id', $v)
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('invoices')
                    ->whereColumn('invoices.commercial_id', 'commercials.id')
                    ->where('invoices.agency_id', $v)
                    ->whereNull('invoices.cancelled_at'))))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->input('search');
                $q->where(fn ($inner) => $inner->where('first_name', 'like', "%{$s}%")
                    ->orWhere('last_name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%"));
            })
            ->addSelect([
                'sales_count' => Invoice::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('commercial_id', 'commercials.id')
                    ->tap($paidFilter),
                'turnover' => Invoice::query()
                    ->selectRaw('coalesce(sum(total_amount), 0)')
                    ->whereColumn('commercial_id', 'commercials.id')
                    ->tap($paidFilter),
                'commission_total' => Invoice::query()
                    ->selectRaw('coalesce(sum(commission_amount), 0)')
                    ->whereColumn('commercial_id', 'commercials.id')
                    ->tap($paidFilter),
            ])
            ->get(['id', 'first_name', 'last_name', 'email', 'agency_id', 'points_balance', 'is_active'])
            ->map(function (Commercial $commercial) {
                return [
                    'id' => $commercial->id,
                    'first_name' => $commercial->first_name,
                    'last_name' => $commercial->last_name,
                    'email' => $commercial->email,
                    'agency_id' => $commercial->agency_id,
                    'points_balance' => (int) $commercial->points_balance,
                    'is_active' => (bool) $commercial->is_active,
                    'is_trainer' => false,
                    'sales_count' => (int) $commercial->sales_count,
                    'turnover' => round((float) $commercial->turnover, 2),
                    'commission_total' => round((float) ($commercial->commission_total ?? 0), 2),
                ];
            });

        // Le classement Employés agrège aussi les formateurs (ventes + points PEKEGNO).
        if ($request->input('kind', $this->defaultKind($request)) === 'employe') {
            // Les utilisateurs « formateur » du périmètre obtiennent leur profil à la volée.
            app(TrainerController::class)->syncUserTrainers($request, $request->agency_id);

            $agencyScope = $this->trainerAgencyScope($request);

            $trainers = Trainer::query()
                ->when($request->agency_id, fn ($q, $v) => $q->where('agency_id', $v))
                ->when($agencyScope !== null, fn ($q) => $q->whereIn('agency_id', $agencyScope))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $s = $request->input('search');
                    $q->where(fn ($inner) => $inner->where('first_name', 'like', "%{$s}%")
                        ->orWhere('last_name', 'like', "%{$s}%")
                        ->orWhere('email', 'like', "%{$s}%"));
                })
                ->get();

            $commercials = $commercials->concat(
                $trainers->map(fn (Trainer $trainer) => $this->rankRowForTrainer($trainer, $from, $to)),
            );
        }

        $sortBy = $request->input('sort_by', 'points_balance');
        $allowedSorts = ['points_balance', 'sales_count', 'turnover', 'commission_total'];
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'points_balance';
        }
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $rows = $commercials
            ->sortBy($sortBy, SORT_REGULAR, $sortDir === 'desc')
            ->values()
            ->take(min((int) $request->input('limit', 50), 100));

        return response()->json($rows);
    }

    /**
     * Rang d'un formateur : points gagnés + ventes payées (formations vendues par
     * son profil ou son compte, et factures de services liées à son compte).
     */
    private function rankRowForTrainer(Trainer $trainer, ?string $from, ?string $to): array
    {
        $paidFilter = fn ($q) => $q->whereNull('cancelled_at')
            ->where('validation_status', Invoice::VALIDATION_VALIDATED)
            ->when($from, fn ($q) => $q->whereDate('invoice_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('invoice_date', '<=', $to));

        $invoiceIds = FormationEnrollment::query()
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('invoice_id')
            ->where(function ($q) use ($trainer) {
                $q->where('seller_trainer_id', $trainer->id);

                if ($trainer->user_id) {
                    $q->orWhere('seller_user_id', $trainer->user_id);
                }
            })
            ->pluck('invoice_id');

        if ($trainer->user_id) {
            $serviceIds = Invoice::query()
                ->tap($paidFilter)
                ->where('seller_user_id', $trainer->user_id)
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')
                        ->from('formation_enrollments')
                        ->whereColumn('formation_enrollments.invoice_id', 'invoices.id');
                })
                ->pluck('id');

            $invoiceIds = $invoiceIds->merge($serviceIds);
        }

        $invoices = Invoice::query()
            ->whereIn('id', $invoiceIds->unique()->flatten())
            ->tap($paidFilter)
            ->get(['id', 'total_amount']);

        return [
            'id' => $trainer->id,
            'first_name' => $trainer->first_name,
            'last_name' => $trainer->last_name,
            'email' => $trainer->email,
            'agency_id' => $trainer->agency_id,
            'points_balance' => (int) $trainer->points_balance,
            'is_active' => (bool) $trainer->is_active,
            'is_trainer' => true,
            'sales_count' => $invoices->count(),
            'turnover' => round((float) $invoices->sum('total_amount'), 2),
            'commission_total' => 0,
        ];
    }

    #[OA\Get(
        path: '/api/commercials/{commercial}/stats',
        summary: 'Statistiques d\'un commercial',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'commercial', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Statistiques'),
        ]
    )]
    public function stats(Request $request, Commercial $commercial): JsonResponse
    {
        $this->scopeByRole(Commercial::whereKey($commercial->id), $request->user())->firstOrFail();

        return $this->buildStats($commercial, $request);
    }

    #[OA\Get(
        path: '/api/commercials/me/stats',
        summary: 'Statistiques du commercial connecté',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Statistiques'),
            new OA\Response(response: 404, description: 'Aucun profil commercial associé'),
        ]
    )]
    public function meStats(Request $request): JsonResponse
    {
        $commercial = $request->user()?->commercialProfile
            // Commercial / community-manager sans fiche (compte créé avant
            // l'auto-création) : on la crée au lieu de répondre 404.
            ?? ($request->user() ? app(\App\Services\CommercialProfileService::class)->ensureFor($request->user()) : null);

        if (! $commercial) {
            return response()->json([
                'message' => 'Aucun profil commercial associé à votre compte.',
            ], 404);
        }

        return $this->buildStats($commercial, $request);
    }

    private function buildStats(Commercial $commercial, Request $request): JsonResponse
    {
        $from = $request->date('from');
        $to = $request->date('to');

        // CA = factures validées (payées ou non), comme le classement et le
        // rapport commercial : avant, seules les factures soldées comptaient.
        $base = $commercial->invoices()
            ->where('validation_status', Invoice::VALIDATION_VALIDATED)
            ->whereNull('cancelled_at')
            ->when($from, fn ($q) => $q->whereDate('invoice_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('invoice_date', '<=', $to));

        $dateExpr = DB::getDriverName() === 'pgsql'
            ? "to_char(invoice_date, 'YYYY-MM')"
            : "strftime('%Y-%m', invoice_date)";

        $monthly = (clone $base)
            ->select(
                DB::raw($dateExpr.' as month'),
                DB::raw('sum(total_amount) as total'),
                DB::raw('count(*) as count'),
            )
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $servicesSold = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.commercial_id', $commercial->id)
            ->where('invoices.validation_status', Invoice::VALIDATION_VALIDATED)
            ->whereNull('invoices.cancelled_at')
            ->when($from, fn ($q) => $q->whereDate('invoices.invoice_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('invoices.invoice_date', '<=', $to))
            ->selectRaw('coalesce(label, \'\') as label, sum(quantity) as quantity, sum(line_total) as total')
            ->groupBy('label')
            ->orderByDesc('total')
            ->get();

        // Source unique de vérité : CommissionEntry / CommissionPayment (le système qui
        // pilote réellement les versements en Comptabilité). Le champ invoices.commission_amount
        // est un champ hérité qui peut diverger (taux figé à la création, etc.) — l'utiliser
        // ici désynchronisait "Mes commissions" du solde réellement payable en Comptabilité.
        $commissionEntries = CommissionEntry::query()
            ->where('beneficiary_commercial_id', $commercial->id)
            ->whereIn('status', [
                CommissionEntry::STATUS_CALCULATED,
                CommissionEntry::STATUS_VALIDATED,
                CommissionEntry::STATUS_PAID,
            ])
            ->with('invoice:id,number')
            ->orderByDesc('created_at')
            ->get();

        $owedCommissions = (float) $commissionEntries
            ->whereIn('status', [CommissionEntry::STATUS_CALCULATED, CommissionEntry::STATUS_VALIDATED])
            ->sum('amount');
        $earnedCommissions = (float) $commissionEntries->sum('amount');

        $commissionPayments = CommissionPayment::query()
            ->where('commercial_id', $commercial->id)
            ->where('rule', 'commission_payment')
            ->with('invoice:id,number')
            ->orderByDesc('created_at')
            ->get();
        $paidCommissions = (float) $commissionPayments->sum('amount');

        // Historique : entrées de commission générées + versements effectués,
        // triés du plus récent au plus ancien.
        $earnedHistory = $commissionEntries->take(50)->map(fn ($entry) => [
            'type' => 'earned',
            'date' => $entry->created_at?->toISOString(),
            'amount' => round((float) $entry->amount, 2),
            'reference' => $entry->invoice?->number,
        ]);
        $paidHistory = $commissionPayments->take(50)->map(fn ($p) => [
            'type' => 'paid',
            'date' => $p->created_at?->toISOString(),
            'amount' => round((float) $p->amount, 2),
            'reference' => $p->invoice?->number,
        ]);
        $commissionHistory = $earnedHistory->concat($paidHistory)
            ->sortByDesc('date')
            ->take(50)
            ->values();

        // Rang par chiffre d'affaires parmi les commerciaux de la même agence
        // (ou toute l'organisation si l'agence n'est pas renseignée).
        $peers = Commercial::query()
            ->kind('commercial')
            ->where('is_active', true)
            ->when($commercial->agency_id, fn ($q) => $q->where('agency_id', $commercial->agency_id))
            ->addSelect([
                'turnover' => Invoice::query()
                    ->selectRaw('coalesce(sum(total_amount), 0)')
                    ->whereColumn('commercial_id', 'commercials.id')
                            ->where('validation_status', Invoice::VALIDATION_VALIDATED)
                    ->whereNull('cancelled_at'),
            ])
            ->get(['id'])
            ->sortByDesc(fn ($c) => (float) $c->turnover)
            ->values();
        $rankPosition = $peers->search(fn ($c) => $c->id === $commercial->id);
        $rank = [
            'position' => $rankPosition === false ? null : $rankPosition + 1,
            'total' => $peers->count(),
        ];

        // CA et nombre de ventes (quantités) : définition unique, la même que le
        // classement « Meilleurs commerciaux » et le rapport commercial.
        $own = \App\Support\CommercialRevenue::byCommercial(
            $from ? \Illuminate\Support\Carbon::parse($from)->startOfDay() : null,
            $to ? \Illuminate\Support\Carbon::parse($to)->endOfDay() : null,
            [$commercial->id],
        )->get($commercial->id);
        $salesCount = (int) ($own->sales_count ?? 0);

        return response()->json([
            'commercial' => array_merge(
                $commercial->only(['id', 'first_name', 'last_name', 'email', 'points_balance', 'commission_type', 'commission_value', 'is_active']),
                [
                    'agency_id' => $commercial->agency_id,
                    // Agence du commercial : indispensable pour l'en-tête du tableau
                    // de bord « moi » (sinon « No agency » alors que le profil en a une).
                    'agency' => $commercial->agency
                        ? ['id' => $commercial->agency->id, 'name' => $commercial->agency->name]
                        : null,
                ],
            ),
            'turnover' => round((float) ($own->revenue ?? 0), 2),
            'sales_count' => $salesCount,
            // Solde restant : commissions gagnées sur factures payées − versements effectués.
            'commissions' => round($owedCommissions, 2),
            'commissions_earned' => round($earnedCommissions, 2),
            'commissions_paid' => round($paidCommissions, 2),
            'commission_history' => $commissionHistory,
            'rank' => $rank,
            'points_balance' => $commercial->points_balance,
            'services_sold' => $servicesSold,
            'monthly' => $monthly,
        ]);
    }

    #[OA\Get(
        path: '/api/commercials/search',
        summary: 'Autocomplétion de commerciaux (nom/email)',
        tags: ['Commerciaux'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Résultats'),
        ]
    )]
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        $intent = $request->input('intent', 'default');

        // L'autocomplete du rapport mensuel ne filtre pas par rôle : il doit
        // proposer TOUS les utilisateurs (commerciaux, employés, formateurs),
        // quel que soit le compte connecté. Pour les autres appels (par exemple
        // la recherche d'employés classique), le filtrage par rôle est conservé.
        if ($intent === 'autocomplete') {
            $commercials = Commercial::query()
                ->kind($request->input('kind', $this->defaultKind($request)))
                ->when($request->agency_id, fn ($query, $agencyId) => $query->where('agency_id', $agencyId))
                ->where(fn ($query) => $query->where('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%"))
                ->limit(10)
                ->get(['id', 'user_id', 'first_name', 'last_name', 'email', 'agency_id'])
                ->map(fn (Commercial $commercial) => $commercial->toArray());
        } else {
            $commercials = $this->scopeByRole(Commercial::query(), $request->user())
                ->kind($request->input('kind', $this->defaultKind($request)))
                ->when($request->agency_id, fn ($query, $agencyId) => $query->where('agency_id', $agencyId))
                ->where(fn ($query) => $query->where('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%"))
                ->limit(10)
                ->get(['id', 'user_id', 'first_name', 'last_name', 'email', 'agency_id'])
                ->map(fn (Commercial $commercial) => $commercial->toArray());
        }

        // Les formateurs de l'agence (avec compte utilisateur) figurent aussi dans
        // l'autocomplete « vendeur » : ce sont des employés qui peuvent vendre.
        $formateurRoleId = DB::table('roles')->where('name', 'formateur')->value('id');

        // Pour l'autocomplete du rapport mensuel, on ne filtre pas le périmètre
        // d'agence des formateurs : il doit pouvoir les sélectionner depuis n'importe
        // quelle agence, même si le compte connecté n'y est pas rattaché.
        $trainerAgencyScope = ($intent === 'autocomplete') ? null : $this->trainerAgencyScope($request);

        $trainersQuery = Trainer::query()
            ->whereNotNull('user_id')
            ->when($request->agency_id, fn ($query, $agencyId) => $query->where('agency_id', $agencyId))
            ->when(
                $formateurRoleId,
                fn ($query) => $query->whereHas('user', fn ($uq) => $uq->where('role_id', $formateurRoleId))
            );

        if ($trainerAgencyScope !== null) {
            $trainersQuery->whereIn('agency_id', $trainerAgencyScope);
        }

        $trainers = $trainersQuery
            ->where(fn ($query) => $query->where('first_name', 'ilike', "%{$q}%")
                ->orWhere('last_name', 'ilike', "%{$q}%")
                ->orWhere('email', 'ilike', "%{$q}%")
                ->orWhere('phone', 'ilike', "%{$q}%"))
            ->limit(10)
            ->get(['id', 'user_id', 'first_name', 'last_name', 'email', 'agency_id'])
            ->map(fn (Trainer $trainer) => array_merge($trainer->only(['id', 'user_id', 'first_name', 'last_name', 'email', 'agency_id']), [
                'kind' => 'formateur',
                'is_trainer' => true,
            ]));

        // Pas de doublon : le même profil ne peut pas cumuler commercial et formateur.
        $ids = $commercials->pluck('id')->flip();
        $trainers = $trainers->reject(fn ($t) => $ids->has($t['id']));

        return response()->json($commercials->concat($trainers)->values());
    }
}
