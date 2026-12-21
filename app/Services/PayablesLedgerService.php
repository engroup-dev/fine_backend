<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\Supplier;
use App\Support\AccountTree;
use App\Support\CreditorStatementFilters;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Per-supplier payables read from the general ledger (user note, Dec 20, 2026:
 * «كشف حساب الدائنين» like the debtors one). Journal lines carry no supplier
 * id, so a supplier's section is every line on its own account
 * (suppliers.account_id), wherever that leaf sits in the tree. Payable
 * accounts that belong to no supplier — leaves of 21 and 221, and 15
 * (advances to suppliers that have no account) — are listed per account, so
 * the report reconciles with the ledger.
 *
 * Balances are credit-normal: positive means the company owes the supplier,
 * negative means an advance the supplier holds.
 */
final class PayablesLedgerService
{
    private const float TOLERANCE = 0.0001;

    /** Days after which an unpaid credit counts as overdue (suppliers carry no payment terms). */
    public const int OVERDUE_AFTER_DAYS = 30;

    /** Payable roots whose leaves with no supplier are listed as other accounts. */
    private const array OTHER_ROOTS = ['21', '221'];

    /** Advances paid to suppliers that have no ledger account of their own. */
    private const string SUPPLIER_ADVANCES = '15';

    /** Readable names for journal source documents. */
    private const array SOURCE_LABELS = [
        'PurchaseOrder' => 'أمر شراء',
        'PaymentRequest' => 'طلب دفع / حوالة',
        'TreasuryVoucher' => 'سند خزينة',
        'Cheque' => 'شيك',
        'PayableSettlement' => 'تسوية التزامات',
        SupplierOpeningBalanceService::SOURCE_TYPE => 'رصيد افتتاحي',
        'StockLot' => 'إدخال مخزون',
        'OverheadExpense' => 'مصروف عمومي',
    ];

    /**
     * @return array{
     *     period: array{from: string, to: string},
     *     generated_at: string,
     *     creditors: list<array<string, mixed>>,
     *     other_accounts: list<array<string, mixed>>,
     *     unlinked_suppliers: list<array{id: string, name: string}>,
     *     totals: array{opening: float, debit: float, credit: float, closing: float, creditors_count: int, aging: array<string, float>, overdue: float},
     * }
     */
    public function creditorStatements(CreditorStatementFilters $filters): array
    {
        $asOf = Carbon::parse($filters->to)->startOfDay();

        $supplierQuery = Supplier::withoutGlobalScopes()->whereNull('deleted_at')->with('operatingUnit:id,name');
        if ($filters->supplierIds !== []) {
            $supplierQuery->whereIn('id', $filters->supplierIds);
        }
        $suppliers = $supplierQuery->get(['id', 'name', 'contact', 'address', 'account_id', 'operating_unit_id', 'default_currency']);

        $linked = $suppliers->whereNotNull('account_id')->keyBy('account_id');
        $allLinkedAccountIds = Supplier::withoutGlobalScopes()->whereNull('deleted_at')->whereNotNull('account_id')->pluck('account_id')->all();

        $otherAccountIds = [];
        if ($filters->includeOther && $filters->supplierIds === []) {
            $candidates = [];
            foreach (self::OTHER_ROOTS as $root) {
                $candidates = array_merge($candidates, AccountTree::subtreeIds($root));
            }
            $advances = Account::query()->where('account_code', self::SUPPLIER_ADVANCES)->value('id');
            if ($advances !== null) {
                $candidates[] = $advances;
            }
            $otherAccountIds = array_values(array_diff(array_unique($candidates), $allLinkedAccountIds));
        }

        $accountIds = array_values(array_unique(array_merge($linked->keys()->all(), $otherAccountIds)));
        if ($accountIds === []) {
            return $this->result($filters, [], [], $this->unlinked($suppliers, $filters->operatingUnitId));
        }

        $openings = $this->lines($accountIds, $filters->operatingUnitId)
            ->whereDate('journal_entries.entry_date', '<', $filters->from)
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
            ->groupBy('journal_lines.account_id')
            ->get()
            ->keyBy('account_id');

        $movements = $this->inLedgerOrder($this->lines($accountIds, $filters->operatingUnitId)
            ->whereDate('journal_entries.entry_date', '>=', $filters->from)
            ->whereDate('journal_entries.entry_date', '<=', $filters->to)
            ->select($this->lineColumns()))
            ->get()
            ->groupBy('account_id');

        $credits = $this->agingCredits($accountIds, $filters->operatingUnitId, $filters->to)->get()->groupBy('account_id');

        $creditors = [];
        foreach ($linked as $accountId => $supplier) {
            $section = $this->section($openings->get($accountId), $movements->get($accountId, collect()), $credits->get($accountId, collect()), $asOf);

            if ($section['lines'] === [] && abs($section['closing_balance']) <= self::TOLERANCE) {
                continue;
            }
            if ($filters->minBalance !== null && $section['closing_balance'] < $filters->minBalance) {
                continue;
            }

            $creditors[] = ['supplier' => $this->supplierMeta($supplier)] + $section;
        }

        usort($creditors, fn (array $a, array $b): int => [$b['closing_balance'], $a['supplier']['name']]
            <=> [$a['closing_balance'], $b['supplier']['name']]);

        $other = [];
        if ($otherAccountIds !== []) {
            $accounts = Account::query()->whereIn('id', $otherAccountIds)->orderBy('account_code')->get(['id', 'account_code', 'name']);
            foreach ($accounts as $account) {
                $section = $this->section($openings->get($account->id), $movements->get($account->id, collect()), $credits->get($account->id, collect()), $asOf);
                if ($section['lines'] === [] && abs($section['closing_balance']) <= self::TOLERANCE) {
                    continue;
                }
                $other[] = ['account' => ['id' => $account->id, 'account_code' => $account->account_code, 'name' => $account->name]] + $section;
            }
        }

        return $this->result($filters, $creditors, $other, $this->unlinked($suppliers, $filters->operatingUnitId));
    }

    /**
     * All-time totals and aging per payable account as of a date.
     *
     * @param  list<string>  $accountIds
     * @return array<string, array{total_debit: float, total_credit: float, net_balance: float, aging: array{current: float, days_31_60: float, days_61_90: float, over_90: float}, overdue_amount: float}>
     */
    public function balances(array $accountIds, string $asOf, ?string $operatingUnitId): array
    {
        if ($accountIds === []) {
            return [];
        }

        $totals = $this->lines($accountIds, $operatingUnitId)
            ->whereDate('journal_entries.entry_date', '<=', $asOf)
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
            ->groupBy('journal_lines.account_id')
            ->get();

        $credits = $this->agingCredits($accountIds, $operatingUnitId, $asOf)->get()->groupBy('account_id');
        $asOfDate = Carbon::parse($asOf)->startOfDay();

        $balances = [];
        foreach ($totals as $row) {
            $debit = round((float) $row->debit, 4);
            $credit = round((float) $row->credit, 4);
            [$aging, $overdue] = $this->age($credits->get($row->account_id, collect()), $debit, $asOfDate);

            $balances[$row->account_id] = [
                'total_debit' => $debit,
                'total_credit' => $credit,
                'net_balance' => round($credit - $debit, 4),
                'aging' => $aging,
                'overdue_amount' => $overdue,
            ];
        }

        return $balances;
    }

    /**
     * One account's statement: opening balance and the period's lines with a running balance.
     *
     * @return array{opening_balance: float, lines: list<array<string, mixed>>, total_debit: float, total_credit: float, closing_balance: float}
     */
    public function accountStatement(string $accountId, ?string $from, ?string $to, ?string $operatingUnitId): array
    {
        $opening = null;
        if ($from !== null) {
            $opening = $this->lines([$accountId], $operatingUnitId)
                ->whereDate('journal_entries.entry_date', '<', $from)
                ->selectRaw('SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
                ->first();
        }

        $query = $this->lines([$accountId], $operatingUnitId)->select($this->lineColumns());
        if ($from !== null) {
            $query->whereDate('journal_entries.entry_date', '>=', $from);
        }
        if ($to !== null) {
            $query->whereDate('journal_entries.entry_date', '<=', $to);
        }

        $section = $this->section($opening, $this->inLedgerOrder($query)->get(), collect(), Carbon::parse($to ?? now())->startOfDay());
        unset($section['aging'], $section['overdue_amount']);

        return $section;
    }

    /**
     * @param  list<array<string, mixed>>  $creditors
     * @param  list<array<string, mixed>>  $other
     * @param  list<array{id: string, name: string}>  $unlinked
     * @return array<string, mixed>
     */
    private function result(CreditorStatementFilters $filters, array $creditors, array $other, array $unlinked): array
    {
        return [
            'period' => ['from' => $filters->from, 'to' => $filters->to],
            'generated_at' => now()->toIso8601String(),
            'overdue_after_days' => self::OVERDUE_AFTER_DAYS,
            'creditors' => $creditors,
            'other_accounts' => $other,
            'unlinked_suppliers' => $unlinked,
            'totals' => $this->totals($creditors),
        ];
    }

    /**
     * Suppliers with no ledger account: their payments sit on 15, so the report can only name them.
     *
     * @param  Collection<int, Supplier>  $suppliers
     * @return list<array{id: string, name: string}>
     */
    private function unlinked(Collection $suppliers, ?string $operatingUnitId): array
    {
        return $suppliers->whereNull('account_id')
            ->when($operatingUnitId !== null, fn (Collection $list) => $list->where('operating_unit_id', $operatingUnitId))
            ->sortBy('name')
            ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $accountIds
     */
    private function lines(array $accountIds, ?string $operatingUnitId): Builder
    {
        $query = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereIn('journal_lines.account_id', $accountIds)
            ->whereNull('journal_entries.deleted_at');

        if ($operatingUnitId !== null) {
            $query->where('journal_lines.operating_unit_id', $operatingUnitId);
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function lineColumns(): array
    {
        return [
            'journal_lines.id',
            'journal_lines.account_id',
            'journal_lines.journal_entry_id',
            'journal_lines.debit',
            'journal_lines.credit',
            'journal_lines.memo',
            'journal_entries.entry_date',
            'journal_entries.reference',
            'journal_entries.description',
            'journal_entries.source_document_type',
            'journal_entries.source_document_id',
        ];
    }

    /**
     * Credit lines up to a date, oldest first per account, for FIFO aging.
     *
     * @param  list<string>  $accountIds
     */
    private function agingCredits(array $accountIds, ?string $operatingUnitId, string $to): Builder
    {
        return $this->inLedgerOrder($this->lines($accountIds, $operatingUnitId)
            ->whereDate('journal_entries.entry_date', '<=', $to)
            ->where('journal_lines.credit', '>', 0)
            ->select(['journal_lines.account_id', 'journal_lines.credit', 'journal_entries.entry_date']));
    }

    private function inLedgerOrder(Builder $query): Builder
    {
        return $query
            ->orderBy('journal_lines.account_id')
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.created_at')
            ->orderBy('journal_entries.reference');
    }

    /**
     * @param  Collection<int, object>  $movements
     * @param  Collection<int, object>  $credits
     * @return array{opening_balance: float, lines: list<array<string, mixed>>, total_debit: float, total_credit: float, closing_balance: float, aging: array<string, float>, overdue_amount: float}
     */
    private function section(?object $opening, Collection $movements, Collection $credits, Carbon $asOf): array
    {
        $openingDebit = (float) ($opening->debit ?? 0);
        $openingBalance = round((float) ($opening->credit ?? 0) - $openingDebit, 4);

        $running = $openingBalance;
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $lines = [];

        foreach ($movements as $row) {
            $debit = round((float) $row->debit, 4);
            $credit = round((float) $row->credit, 4);
            $running = round($running + $credit - $debit, 4);
            $totalDebit += $debit;
            $totalCredit += $credit;

            $lines[] = [
                'id' => $row->id,
                'date' => substr((string) $row->entry_date, 0, 10),
                'reference' => $row->reference,
                // The line memo often repeats the entry's description (vouchers): add it only when it says more.
                'description' => $row->memo !== null && $row->memo !== '' && ! str_contains((string) $row->description, (string) $row->memo)
                    ? trim("{$row->description} — {$row->memo}", ' —')
                    : $row->description,
                'source_type' => $row->source_document_type,
                'source_label' => self::SOURCE_LABELS[$row->source_document_type] ?? ($row->source_document_type === null ? 'قيد يدوي' : $row->source_document_type),
                'source_id' => $row->source_document_id,
                'journal_entry_id' => $row->journal_entry_id,
                'debit' => $debit,
                'credit' => $credit,
                'running_balance' => $running,
            ];
        }

        $totalDebit = round($totalDebit, 4);
        $totalCredit = round($totalCredit, 4);
        [$aging, $overdue] = $this->age($credits, $openingDebit + $totalDebit, $asOf);

        return [
            'opening_balance' => $openingBalance,
            'lines' => $lines,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'closing_balance' => round($openingBalance + $totalCredit - $totalDebit, 4),
            'aging' => $aging,
            'overdue_amount' => $overdue,
        ];
    }

    /**
     * FIFO aging: every debit (payment) up to the as-of date settles the oldest
     * credits first; what is left of each credit is bucketed by its age.
     *
     * @param  Collection<int, object>  $credits  ordered oldest first
     * @return array{0: array{current: float, days_31_60: float, days_61_90: float, over_90: float}, 1: float}
     */
    private function age(Collection $credits, float $totalDebit, Carbon $asOf): array
    {
        $aging = ['current' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'over_90' => 0.0];
        $overdue = 0.0;
        $remainingDebit = round($totalDebit, 4);

        foreach ($credits as $row) {
            $amount = round((float) $row->credit, 4);

            if ($remainingDebit >= $amount) {
                $remainingDebit = round($remainingDebit - $amount, 4);

                continue;
            }

            $unpaid = round($amount - $remainingDebit, 4);
            $remainingDebit = 0.0;

            $days = (int) Carbon::parse(substr((string) $row->entry_date, 0, 10))->diffInDays($asOf);

            $bucket = match (true) {
                $days <= 30 => 'current',
                $days <= 60 => 'days_31_60',
                $days <= 90 => 'days_61_90',
                default => 'over_90',
            };
            $aging[$bucket] += $unpaid;

            if ($days > self::OVERDUE_AFTER_DAYS) {
                $overdue += $unpaid;
            }
        }

        return [array_map(fn (float $value): float => round($value, 4), $aging), round($overdue, 4)];
    }

    /**
     * @return array{id: string, name: string, contact: string, address: string, operating_unit_id: string|null, operating_unit_name: string, currency: string, account_id: string|null}
     */
    private function supplierMeta(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'contact' => $supplier->contact ?? '',
            'address' => $supplier->address ?? '',
            'operating_unit_id' => $supplier->operating_unit_id,
            'operating_unit_name' => $supplier->operatingUnit?->name ?? '—',
            'currency' => $supplier->default_currency ?? 'LYD',
            'account_id' => $supplier->account_id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $creditors
     * @return array{opening: float, debit: float, credit: float, closing: float, creditors_count: int, aging: array<string, float>, overdue: float}
     */
    private function totals(array $creditors): array
    {
        $aging = ['current' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'over_90' => 0.0];
        foreach ($creditors as $creditor) {
            foreach ($aging as $bucket => $sum) {
                $aging[$bucket] = $sum + $creditor['aging'][$bucket];
            }
        }

        $sum = fn (string $key): float => round(array_sum(array_column($creditors, $key)), 4);

        return [
            'opening' => $sum('opening_balance'),
            'debit' => $sum('total_debit'),
            'credit' => $sum('total_credit'),
            'closing' => $sum('closing_balance'),
            'creditors_count' => count($creditors),
            'aging' => array_map(fn (float $value): float => round($value, 4), $aging),
            'overdue' => $sum('overdue_amount'),
        ];
    }
}
