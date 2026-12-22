<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingCategory;
use App\Models\AccountingTransaction;
use App\Models\Income;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\IncomeService;
use App\Services\ScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Entrées d'argent hors facture : même périmètre et mêmes règles que les
 * sorties (ExpenseController).
 */
class IncomeController extends Controller
{
    private const NO_ID = '00000000-0000-0000-0000-000000000000';

    public const TRANSFER_NOT_INCOME_MESSAGE = "Un approvisionnement depuis une autre caisse ou la banque est un transfert entre caisses, pas une entrée d'argent : utilisez Caisses du jour → Transfert.";

    private const RELATIONS = ['agency', 'country:id,name', 'category', 'requestor', 'department'];

    public function __construct(private readonly IncomeService $incomeService) {}

    public function index(Request $request): JsonResponse
    {
        $query = Income::query()->with(['agency', 'country:id,name', 'category', 'requestor']);
        $user = $request->user();

        $agencyIds = $this->allowedAgencyIds($user);
        $administration = $this->isAdministration($user);
        if ($agencyIds !== null || ! $administration) {
            $countryIds = app(ScopeService::class)->countryIds($user);

            $query->where(function ($q) use ($agencyIds, $administration, $countryIds) {
                $agencyIds === null
                    ? $q->whereNotNull('agency_id')
                    : $q->whereIn('agency_id', $agencyIds ?: [self::NO_ID]);

                if ($administration) {
                    $q->orWhere(fn ($sub) => $sub
                        ->whereNull('agency_id')
                        ->when($countryIds !== null, fn ($c) => $c->whereIn('country_id', $countryIds ?: [self::NO_ID])));
                }
            });
        }

        if ($request->boolean('administration')) {
            $query->whereNull('agency_id')->whereNotNull('country_id');
        }
        if ($request->filled('country_id')) {
            $query->where('country_id', $request->input('country_id'));
        }
        if ($request->filled('status')) {
            $query->ofStatus($request->input('status'));
        }
        if ($request->filled('agency_id')) {
            $query->where('agency_id', $request->input('agency_id'));
        }
        if ($request->filled('from')) {
            $query->where('income_date', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->where('income_date', '<=', $request->input('to'));
        }
        if ($request->filled('search')) {
            $s = $request->input('search');
            $query->where(fn ($q) => $q->where('number', 'like', "%{$s}%")
                ->orWhere('payer', 'like', "%{$s}%")
                ->orWhere('note', 'like', "%{$s}%"));
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return response()->json($query->orderByDesc('income_date')->orderByDesc('number')->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agency_id' => ['required_without:country_id', 'nullable', 'uuid', 'exists:agencies,id'],
            'country_id' => ['required_without:agency_id', 'nullable', 'uuid', 'exists:countries,id'],
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'],
            'category_id' => ['required', 'uuid', 'exists:accounting_categories,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'income_date' => ['required', 'date'],
            'payer' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->assertIncomeCategory($data['category_id']);
        $data = $this->administrationAttributes($data, $request);

        $income = Income::create($data + [
            'number' => Income::generateNextNumber(),
            'status' => Income::STATUS_DRAFT,
            'requested_by' => $request->user()->id,
        ]);

        return response()->json($income->fresh()->load(self::RELATIONS), 201);
    }

    public function show(Request $request, Income $income): JsonResponse
    {
        $this->assertInScope($request, $income);

        return response()->json($income->load([
            ...self::RELATIONS, 'approver', 'rejector', 'receiver', 'treasuryAccount',
        ]));
    }

    public function update(Request $request, Income $income): JsonResponse
    {
        $this->assertInScope($request, $income);
        abort_if($income->cancelled_at !== null, 422, 'Cette entrée est annulée.');
        abort_unless(
            in_array($income->status, [Income::STATUS_DRAFT, Income::STATUS_SUBMITTED, Income::STATUS_REJECTED], true),
            422,
            'Une entrée validée, encaissée ou clôturée ne peut plus être modifiée.'
        );

        $data = $request->validate([
            'department_id' => ['nullable', 'uuid', 'exists:departments,id'],
            'category_id' => ['required', 'uuid', 'exists:accounting_categories,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'income_date' => ['required', 'date'],
            'payer' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->assertIncomeCategory($data['category_id']);
        if ($income->agency_id === null) {
            $data['department_id'] = null;
        }
        $income->update($data);

        return response()->json($income->fresh()->load(self::RELATIONS));
    }

    public function destroy(Request $request, Income $income): JsonResponse
    {
        $this->assertInScope($request, $income);
        abort_unless(
            in_array($income->status, [Income::STATUS_DRAFT, Income::STATUS_REJECTED], true),
            422,
            'Seule une entrée en brouillon ou rejetée peut être supprimée.'
        );

        $income->delete();

        return response()->json(null, 204);
    }

    /** Justificatif (photo ou PDF du reçu remis), remplace le précédent. */
    public function uploadJustification(Income $income, Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic,pdf', 'max:8192'],
        ]);

        $user = $request->user();
        abort_unless(
            collect(['entrees.creer', 'entrees.modifier', 'entrees.valider', 'entrees.encaisser'])->contains(fn ($p) => $user->hasPermission($p)),
            403,
            'Vous ne pouvez pas joindre de justificatif.'
        );
        $this->assertInScope($request, $income);

        $previous = $income->justification_path;
        $path = $request->file('file')->store('income-justifications', 'public');
        $income->update(['justification_path' => $path]);

        if ($previous && $previous !== $path && ! str_starts_with($previous, 'http')) {
            Storage::disk('public')->delete($previous);
        }

        return response()->json($income->fresh()->load(self::RELATIONS));
    }

    public function submit(Income $income, Request $request): JsonResponse
    {
        $this->assertInScope($request, $income);
        $income = $this->incomeService->submit($income, $request->user()->id);

        return response()->json($income->fresh()->load(self::RELATIONS));
    }

    public function approve(Income $income, Request $request): JsonResponse
    {
        $this->assertInScope($request, $income);
        $income = $this->incomeService->approve($income, $request->user()->id);

        return response()->json($income->fresh()->load([...self::RELATIONS, 'approver']));
    }

    public function reject(Request $request, Income $income): JsonResponse
    {
        $this->assertInScope($request, $income);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $income = $this->incomeService->reject($income, $data['reason'], $request->user()->id);

        return response()->json($income->fresh()->load([...self::RELATIONS, 'rejector']));
    }

    public function receive(Request $request, Income $income): JsonResponse
    {
        $this->assertInScope($request, $income);
        $data = $request->validate([
            'treasury_account_id' => ['required', 'uuid', 'exists:treasury_accounts,id'],
        ]);
        // On n'encaisse que dans une caisse que l'on voit (la caissière : C seulement).
        abort_unless(
            TreasuryAccount::find($data['treasury_account_id'])?->isVisibleTo($request->user()),
            403,
            "Vous n'avez pas accès à cette caisse."
        );

        $income = $this->incomeService->receive($income, $data['treasury_account_id'], $request->user()->id);

        return response()->json($income->fresh()->load([...self::RELATIONS, 'approver', 'receiver', 'treasuryAccount']));
    }

    public function close(Income $income, Request $request): JsonResponse
    {
        $this->assertInScope($request, $income);

        return response()->json($this->incomeService->close($income, $request->user()->id)->fresh());
    }

    public function reopen(Income $income, Request $request): JsonResponse
    {
        $this->assertInScope($request, $income);

        return response()->json($this->incomeService->reopen($income, $request->user()->id)->fresh());
    }

    public function cancel(Income $income, Request $request): JsonResponse
    {
        $this->assertInScope($request, $income);
        $income = $this->incomeService->cancel($income, $request->user()->id);

        return response()->json($income->fresh()->load(self::RELATIONS));
    }

    /** Une entrée porte une catégorie de recette, et un transfert entre caisses n'en est pas une. */
    private function assertIncomeCategory(string $categoryId): void
    {
        $category = AccountingCategory::find($categoryId);
        abort_if($category?->type !== 'income', 422, "La catégorie comptable de l'entrée doit être de type recette.");
        abort_if(AccountingTransaction::looksLikeTransfer($category->name), 422, self::TRANSFER_NOT_INCOME_MESSAGE);
    }

    /**
     * Agences dont l'utilisateur voit et traite les entrées (null = toutes).
     * Une caissière sans agence affectée n'en voit aucune.
     *
     * @return array<int, string>|null
     */
    private function allowedAgencyIds(?User $user): ?array
    {
        $scope = app(ScopeService::class);
        if (! $user || $scope->isGlobal($user)) {
            return $user ? null : [];
        }

        $ids = $scope->agencyIds($user);

        return $ids === null && $user->role?->name === 'caissier' ? [] : $ids;
    }

    private function isAdministration(?User $user): bool
    {
        return in_array($user?->role?->name, ExpenseController::ADMINISTRATION_ROLES, true);
    }

    private function canHandleAdministration(?User $user, ?string $countryId): bool
    {
        if (! $this->isAdministration($user)) {
            return false;
        }
        $countryIds = app(ScopeService::class)->countryIds($user);

        return $countryIds === null || in_array($countryId, $countryIds, true);
    }

    /** Une entrée hors du périmètre de l'utilisateur n'existe pas pour lui. */
    private function assertInScope(Request $request, Income $income): void
    {
        $user = $request->user();
        $agencyIds = $this->allowedAgencyIds($user);

        $visible = $income->agency_id !== null
            ? ($agencyIds === null || in_array($income->agency_id, $agencyIds, true))
            : $this->canHandleAdministration($user, $income->country_id);

        abort_unless($visible, 404, 'Entrée introuvable.');
    }

    /** Entrée d'une agence du périmètre, ou de l'Administration d'un pays (rôles centraux). */
    private function administrationAttributes(array $data, Request $request): array
    {
        if (! empty($data['agency_id'])) {
            $agencyIds = $this->allowedAgencyIds($request->user());
            abort_unless(
                $agencyIds === null || in_array($data['agency_id'], $agencyIds, true),
                403,
                'Agence hors de votre périmètre.'
            );
            unset($data['country_id']);

            return $data;
        }

        abort_unless(
            $this->isAdministration($request->user()),
            403,
            "Seuls l'administrateur, la direction générale et le comptable saisissent les entrées de l'Administration."
        );
        abort_unless(
            $this->canHandleAdministration($request->user(), $data['country_id'] ?? null),
            403,
            'Pays hors de votre périmètre.'
        );
        $data['agency_id'] = null;
        $data['department_id'] = null;

        return $data;
    }
}
