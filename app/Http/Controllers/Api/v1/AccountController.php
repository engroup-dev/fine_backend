<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Enums\AccountStatus;
use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\v1\ReparentAccountRequest;
use App\Models\Account;
use App\Models\ChartOfAccounts;
use App\Models\Company;
use App\Models\JournalLine;
use App\Services\AccountLedgerService;
use App\Services\TrialBalanceService;
use App\Support\CurrentUnitContext;
use App\Support\ReferenceGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class AccountController extends Controller
{
    use ResolvesReportScope;

    public function __construct(
        private readonly CurrentUnitContext $unitContext,
    ) {}

    /**
     * Tables that link to an account; a linked account cannot be deleted.
     *
     * @var array<string, string>
     */
    private const ACCOUNT_REFERENCES = [
        'clients' => 'account_id',
        'suppliers' => 'account_id',
        'cash_accounts' => 'account_id',
        'inventory_item_accounts' => 'account_id',
        'operating_unit_accounts' => 'account_id',
        'fixed_assets' => 'account_id',
        'operating_units' => 'revenue_account_id',
        'purchase_orders' => 'payment_source_account_id',
    ];

    public function index(): JsonResponse
    {
        $rawAccounts = Account::query()
            ->withSum(['journalLines as direct_debit' => fn ($q) => $q->posted()], 'debit')
            ->withSum(['journalLines as direct_credit' => fn ($q) => $q->posted()], 'credit')
            ->orderBy('account_code')
            ->get();

        $childrenMap = [];
        $accountsById = [];

        foreach ($rawAccounts as $account) {
            $accountsById[$account->id] = $account;
            $parentId = $account->parent_account_id;
            if ($parentId !== null) {
                $childrenMap[$parentId][] = $account->id;
            }
        }

        $rollupTotals = [];

        $computeRollup = function (string $accountId) use (&$computeRollup, &$rollupTotals, $accountsById, $childrenMap): array {
            if (isset($rollupTotals[$accountId])) {
                return $rollupTotals[$accountId];
            }

            $account = $accountsById[$accountId] ?? null;
            if ($account === null) {
                return ['debit' => 0.0, 'credit' => 0.0];
            }

            $debit = (float) ($account->direct_debit ?? 0);
            $credit = (float) ($account->direct_credit ?? 0);

            if (isset($childrenMap[$accountId])) {
                foreach ($childrenMap[$accountId] as $childId) {
                    $childTotals = $computeRollup($childId);
                    $debit += $childTotals['debit'];
                    $credit += $childTotals['credit'];
                }
            }

            $rollupTotals[$accountId] = [
                'debit' => round($debit, 4),
                'credit' => round($credit, 4),
            ];

            return $rollupTotals[$accountId];
        };

        foreach ($rawAccounts as $account) {
            $computeRollup($account->id);
        }

        $accounts = $rawAccounts->map(function (Account $account) use ($rollupTotals, $childrenMap): array {
            $directDebit = round((float) ($account->direct_debit ?? 0), 4);
            $directCredit = round((float) ($account->direct_credit ?? 0), 4);
            $directBalance = in_array($account->type, ['asset', 'expense'], true)
                ? round($directDebit - $directCredit, 4)
                : round($directCredit - $directDebit, 4);

            $totals = $rollupTotals[$account->id] ?? ['debit' => $directDebit, 'credit' => $directCredit];
            $debit = $totals['debit'];
            $credit = $totals['credit'];

            $balance = in_array($account->type, ['asset', 'expense'], true)
                ? round($debit - $credit, 4)
                : round($credit - $debit, 4);

            return [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
                'section' => $account->section,
                'currency' => $account->currency,
                'status' => $account->status->value,
                'parent_account_id' => $account->parent_account_id,
                'is_main' => $account->parent_account_id === null,
                'total_debit' => $debit,
                'total_credit' => $credit,
                'balance' => $balance,
                'direct_debit' => $directDebit,
                'direct_credit' => $directCredit,
                'direct_balance' => $directBalance,
                'has_children' => ! empty($childrenMap[$account->id]),
            ];
        });

        return response()->json([
            'data' => $accounts,
            'meta' => ['count' => $accounts->count()],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $account = Account::with(['parent:id,account_code,name,type'])->findOrFail($id);

        $descendantIds = $this->getDescendantAccountIds($account->id);
        $allAccountIds = array_merge([$account->id], $descendantIds);

        $unitId = $this->resolveReportUnitId($request, $this->unitContext);

        // Direct lines
        $directQuery = $account->journalLines()->posted();
        if ($unitId) {
            $directQuery->where('operating_unit_id', $unitId);
        }
        $directDebit = round((float) (clone $directQuery)->sum('debit'), 4);
        $directCredit = round((float) (clone $directQuery)->sum('credit'), 4);
        $directBalance = in_array($account->type, ['asset', 'expense'], true)
            ? round($directDebit - $directCredit, 4)
            : round($directCredit - $directDebit, 4);
        $directTransactionCount = (clone $directQuery)->count();

        // Rolled-up lines (self + all descendants)
        $rolledQuery = JournalLine::query()->posted()->whereIn('account_id', $allAccountIds);
        if ($unitId) {
            $rolledQuery->where('operating_unit_id', $unitId);
        }
        $totalDebit = round((float) (clone $rolledQuery)->sum('debit'), 4);
        $totalCredit = round((float) (clone $rolledQuery)->sum('credit'), 4);
        $balance = in_array($account->type, ['asset', 'expense'], true)
            ? round($totalDebit - $totalCredit, 4)
            : round($totalCredit - $totalDebit, 4);
        $transactionCount = (clone $rolledQuery)->count();

        $currencyBalances = (clone $rolledQuery)
            ->whereNotNull('currency')
            ->selectRaw('
                currency,
                SUM(CASE WHEN debit > 0 THEN original_amount ELSE -original_amount END) as original_balance,
                SUM(debit - credit) as lyd_balance
            ')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'original_balance' => round((float) $row->original_balance, 4),
                'lyd_balance' => round((float) $row->lyd_balance, 4),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
                'section' => $account->section,
                'currency' => $account->currency,
                'currency_balances' => $currencyBalances,
                'status' => $account->status->value,
                'parent_account_id' => $account->parent_account_id,
                'is_main' => $account->parent_account_id === null,
                'parent' => $account->parent,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'balance' => $balance,
                'direct_debit' => $directDebit,
                'direct_credit' => $directCredit,
                'direct_balance' => $directBalance,
                'has_children' => count($descendantIds) > 0,
                'transaction_count' => $transactionCount,
                'direct_transaction_count' => $directTransactionCount,
                // FR-GL-007: balance brought into the current year, opening entries included, on the account's normal side.
                'fiscal_year_opening_balance' => $this->onNormalSide($account->type, app(AccountLedgerService::class)
                    ->yearOpeningBalance($allAccountIds, now()->startOfYear()->toDateString(), $unitId)),
                'current_balance' => $balance,
                'created_at' => $account->created_at?->toISOString(),
            ],
        ]);
    }

    /**
     * Freeze or reactivate an account (FR-GL-002, ACC-14). Freezing keeps the
     * history and balance; it only stops new postings and links. The change is
     * audit-logged by the Account observer.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(AccountStatus::class)],
        ]);

        $account->update(['status' => $validated['status']]);

        return response()->json([
            'message' => 'Account status updated.',
            'data' => ['id' => $account->id, 'account_code' => $account->account_code, 'status' => $account->status->value],
        ]);
    }

    /**
     * BR-GL-003: two accounts under the same parent may not share a name
     * (trimmed, case-insensitive). Client sub-accounts under different
     * parents may still share one.
     */
    private function duplicateNameResponse(string $name, ?string $parentId, ?string $exceptId = null): ?JsonResponse
    {
        $normalized = mb_strtolower(trim($name));

        $clash = Account::query()
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_account_id'), fn ($q) => $q->where('parent_account_id', $parentId))
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['id', 'name', 'account_code'])
            ->first(fn (Account $sibling): bool => mb_strtolower(trim($sibling->name)) === $normalized);

        if ($clash === null) {
            return null;
        }

        return response()->json([
            'message' => "Another account under the same parent is already named \"{$clash->name}\" ({$clash->account_code}).",
            'code' => 'ACCOUNT_NAME_DUPLICATE',
            'account_code' => $clash->account_code,
        ], 422);
    }

    /**
     * Account statement (FR-FREP-004): opening balance, lines oldest first with
     * the running balance, closing balance. `all=1` returns every line for
     * printing or CSV.
     */
    public function ledger(Request $request, string $id, AccountLedgerService $ledger): JsonResponse
    {
        $account = Account::findOrFail($id);

        $validated = $request->validate([
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'order' => ['sometimes', 'string', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
        ]);

        $accountIds = $request->boolean('include_children')
            ? array_merge([$account->id], $this->getDescendantAccountIds($account->id))
            : [$account->id];

        return response()->json($ledger->statement(
            $account,
            $accountIds,
            from: $validated['from'] ?? null,
            to: $validated['to'] ?? null,
            operatingUnitId: $this->resolveReportUnitId($request, $this->unitContext),
            search: $validated['search'] ?? null,
            order: $validated['order'] ?? 'asc',
            perPage: (int) ($validated['per_page'] ?? 25),
            page: (int) ($validated['page'] ?? 1),
            all: $request->boolean('all'),
            currency: $validated['currency'] ?? null,
        ));
    }

    /**
     * Summary statement (user note, Dec 20, 2026: «كشف إجمالي»): for the
     * period, one row per sub-account of the account (opening, debit, credit,
     * closing), rolled up from the ledger like the trial balance. `view=leaf`
     * lists every leaf below the account instead of its direct children.
     */
    public function summary(Request $request, string $id, TrialBalanceService $trialBalance): JsonResponse
    {
        $account = Account::findOrFail($id);

        $validated = $request->validate([
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'view' => ['sometimes', 'string', 'in:children,leaf'],
            'include_zero' => ['sometimes', 'boolean'],
        ]);

        $report = $trialBalance->build(
            from: $validated['from'] ?? null,
            to: $validated['to'] ?? null,
            operatingUnitId: $this->resolveReportUnitId($request, $this->unitContext),
            includeZero: $request->boolean('include_zero'),
            view: $validated['view'] ?? 'children',
            rootAccountId: $account->id,
        );

        unset($report['balanced']);

        return response()->json([
            ...$report,
            'account' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
            ],
        ]);
    }

    /**
     * Recursively collect all descendant account IDs for an account.
     *
     * @return list<string>
     */
    /**
     * A signed debit-minus-credit amount shown on the account's normal side.
     */
    private function onNormalSide(string $type, float $signed): float
    {
        return in_array($type, ['asset', 'expense'], true) ? $signed : round(-$signed, 4);
    }

    private function getDescendantAccountIds(string $accountId): array
    {
        $childIds = Account::where('parent_account_id', $accountId)->pluck('id')->all();
        $descendants = $childIds;

        foreach ($childIds as $childId) {
            $descendants = array_merge($descendants, $this->getDescendantAccountIds($childId));
        }

        return $descendants;
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_code' => 'required|string|max:50|unique:accounts,account_code',
            'name' => 'required|string|max:255',
            'type' => 'required|string|in:asset,liability,equity,revenue,expense',
            'parent_account_id' => 'nullable|uuid|exists:accounts,id',
            'currency' => 'nullable|string|size:3',
            'section' => 'nullable|string|max:100',
        ]);

        $parent = null;
        if (! empty($validated['parent_account_id'])) {
            $parent = Account::findOrFail($validated['parent_account_id']);
            if ($parent->type !== $validated['type']) {
                return response()->json([
                    'message' => 'Account type must match parent account type.',
                    'errors' => [
                        'type' => ['The account type must match parent account type ('.$parent->type.').'],
                    ],
                ], 422);
            }
        }

        if ($duplicate = $this->duplicateNameResponse($validated['name'], $validated['parent_account_id'] ?? null)) {
            return $duplicate;
        }

        $company = Company::first();
        if ($company === null) {
            return response()->json(['message' => 'No company exists.'], 422);
        }

        $coaId = $parent?->chart_of_accounts_id
            ?? ChartOfAccounts::firstOrCreate(
                ['company_id' => $company->id],
                ['name' => 'دليل الحسابات الرئيسي']
            )->id;

        $account = Account::create([
            'chart_of_accounts_id' => $coaId,
            'account_code' => $validated['account_code'],
            'name' => $validated['name'],
            'type' => $validated['type'],
            'section' => $validated['section'] ?? null,
            'currency' => strtoupper($validated['currency'] ?? $company->default_currency ?? 'LYD'),
            'parent_account_id' => $validated['parent_account_id'] ?? null,
        ]);

        return response()->json([
            'message' => 'Account created successfully.',
            'data' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
                'currency' => $account->currency,
                'parent_account_id' => $account->parent_account_id,
                'total_debit' => 0.0,
                'total_credit' => 0.0,
                'balance' => 0.0,
            ],
        ], 201);
    }

    /**
     * Move an account to a new parent. Allowed even when the account has
     * journal lines — the `account_id` doesn't change, only the tree
     * position. Existing children of the account come along automatically
     * (they reference the account by id, which doesn't change).
     *
     * Cross-checks (main-account, self-parent, type match, chart match,
     * cycle) live in `ReparentAccountRequest::withValidator`.
     */
    public function reparent(ReparentAccountRequest $request, string $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        $account->parent_account_id = $request->input('parent_account_id');
        $account->save();

        $fresh = $account->fresh('parent');
        $linesQuery = $fresh->journalLines()->posted();
        $debit = round((float) $linesQuery->sum('debit'), 4);
        $credit = round((float) $linesQuery->sum('credit'), 4);
        $balance = in_array($fresh->type, ['asset', 'expense'], true)
            ? round($debit - $credit, 4)
            : round($credit - $debit, 4);

        return response()->json([
            'message' => 'تم تغيير الحساب الأب بنجاح',
            'data' => [
                'id' => $fresh->id,
                'account_code' => $fresh->account_code,
                'name' => $fresh->name,
                'type' => $fresh->type,
                'section' => $fresh->section,
                'currency' => $fresh->currency,
                'parent_account_id' => $fresh->parent_account_id,
                'is_main' => $fresh->parent_account_id === null,
                'parent' => $fresh->parent
                    ? [
                        'id' => $fresh->parent->id,
                        'account_code' => $fresh->parent->account_code,
                        'name' => $fresh->parent->name,
                        'type' => $fresh->parent->type,
                    ]
                    : null,
                'total_debit' => $debit,
                'total_credit' => $credit,
                'balance' => $balance,
            ],
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $account = Account::findOrFail($id);
        $isMain = $account->parent_account_id === null;

        $rules = [
            'name' => 'required|string|max:255',
        ];
        if (! $isMain) {
            $rules['account_code'] = 'sometimes|required|string|max:50|unique:accounts,account_code,'.$account->id;
        }

        $validated = $request->validate($rules);

        if ($isMain && $request->filled('account_code') && $request->input('account_code') !== $account->account_code) {
            return response()->json([
                'message' => 'Cannot change account code on a main account.',
                'code' => 'MAIN_ACCOUNT_CODE_LOCKED',
            ], 422);
        }

        // Every posting resolves its account by code: renaming the code of an
        // account with history would silently re-point those postings' meaning.
        if ($request->filled('account_code') && $request->input('account_code') !== $account->account_code
            && $account->journalLines()->exists()) {
            return response()->json([
                'message' => 'Cannot change the code of an account that has postings.',
                'code' => 'ACCOUNT_CODE_LOCKED',
            ], 422);
        }

        if ($duplicate = $this->duplicateNameResponse($validated['name'], $account->parent_account_id, $account->id)) {
            return $duplicate;
        }

        $payload = ['name' => $validated['name']];
        if (! $isMain && isset($validated['account_code'])) {
            $payload['account_code'] = $validated['account_code'];
        }
        if ($request->filled('currency')) {
            $payload['currency'] = strtoupper((string) $request->input('currency'));
        }
        if ($request->has('section')) {
            $payload['section'] = $request->input('section');
        }

        $account->update($payload);

        return response()->json([
            'message' => 'Account updated successfully.',
            'data' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'type' => $account->type,
                'currency' => $account->currency,
                'parent_account_id' => $account->parent_account_id,
                'is_main' => $isMain,
            ],
        ]);
    }

    /**
     * Posted history is never destroyed (BR-GL-004): an account with journal
     * lines — even on soft-deleted entries — or anything pointing at it stays.
     */
    public function destroy(string $id): JsonResponse
    {
        $account = Account::findOrFail($id);

        if ($account->parent_account_id === null) {
            return response()->json([
                'message' => 'Main accounts cannot be deleted.',
                'code' => 'MAIN_ACCOUNT_NOT_DELETABLE',
            ], 422);
        }

        if ($account->journalLines()->exists()) {
            return response()->json([
                'message' => 'Account has journal lines and cannot be deleted.',
                'code' => 'ACCOUNT_HAS_TRANSACTIONS',
            ], 422);
        }

        if ($account->children()->exists()) {
            return response()->json([
                'message' => 'Account has child accounts and cannot be deleted.',
                'code' => 'ACCOUNT_HAS_CHILDREN',
            ], 422);
        }

        $table = ReferenceGuard::firstReference(self::ACCOUNT_REFERENCES, $account->id);

        if ($table !== null) {
            return response()->json([
                'message' => "Account is still linked from {$table} and cannot be deleted.",
                'code' => 'ACCOUNT_IN_USE',
                'table' => $table,
            ], 422);
        }

        $account->delete();

        return response()->json(['message' => 'Account deleted successfully.'], 200);
    }

    /**
     * Rebuild an empty chart. Refused once anything has been posted: the
     * ledger is never wiped to make room for a new chart.
     */
    public function wipe(): JsonResponse
    {
        if (JournalLine::query()->exists()) {
            return response()->json([
                'message' => 'Cannot wipe accounts while journal transactions exist.',
                'code' => 'ACCOUNT_HAS_TRANSACTIONS',
            ], 422);
        }

        $deletedCount = 0;
        DB::transaction(function () use (&$deletedCount) {
            if (Schema::hasTable('operating_unit_accounts')) {
                DB::table('operating_unit_accounts')->delete();
            }
            if (Schema::hasTable('cash_accounts') && Schema::hasColumn('cash_accounts', 'account_id')) {
                DB::table('cash_accounts')->update(['account_id' => null]);
            }
            if (Schema::hasTable('operating_units') && Schema::hasColumn('operating_units', 'revenue_account_id')) {
                DB::table('operating_units')->update(['revenue_account_id' => null]);
            }
            if (Schema::hasTable('suppliers') && Schema::hasColumn('suppliers', 'account_id')) {
                DB::table('suppliers')->update(['account_id' => null]);
            }
            if (Schema::hasTable('fixed_assets') && Schema::hasColumn('fixed_assets', 'account_id')) {
                DB::table('fixed_assets')->update(['account_id' => null]);
            }
            if (Schema::hasTable('purchase_orders') && Schema::hasColumn('purchase_orders', 'payment_source_account_id')) {
                DB::table('purchase_orders')->update(['payment_source_account_id' => null]);
            }

            // Unlink self-referential parent_account_id
            Account::query()->update(['parent_account_id' => null]);

            // Delete all accounts
            $deletedCount = Account::query()->delete();
        });

        return response()->json([
            'message' => 'All accounts wiped successfully.',
            'deleted_count' => $deletedCount,
        ], 200);
    }
}
