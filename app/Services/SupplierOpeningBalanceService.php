<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\JournalEntryType;
use App\Exceptions\LedgerRuleException;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Support\LedgerAccounts;

/**
 * What the company already owed a supplier (or had advanced to it) on the day
 * it started using the system. It posts once, on the supplier's own ledger
 * account against equity 34 (أرصدة افتتاحية): credit the supplier for a
 * positive figure (a payable), debit it for a negative one (an advance).
 *
 * The supplier balance report and statement read the entry back, so the
 * opening figure sits in the same place as the supplier's later purchases
 * and payments.
 */
final class SupplierOpeningBalanceService
{
    public const SOURCE_TYPE = 'SupplierOpening';

    public function __construct(
        private readonly AccountingService $accountingService,
    ) {}

    public function openingEntry(Supplier $supplier): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_document_type', self::SOURCE_TYPE)
            ->where('source_document_id', $supplier->id)
            ->first();
    }

    /**
     * @throws LedgerRuleException
     */
    public function post(Supplier $supplier, float $amount, ?string $entryDate = null, ?User $user = null): JournalEntry
    {
        $amount = round($amount, 4);

        if ($amount === 0.0) {
            throw new LedgerRuleException('الرصيد الافتتاحي يجب ألا يساوي صفرًا.', 'OPENING_BALANCE_ZERO');
        }

        if ($this->openingEntry($supplier) !== null) {
            throw new LedgerRuleException(
                "الرصيد الافتتاحي للمورد «{$supplier->name}» مُرحّل مسبقًا؛ صحّحه بقيد تسوية يدوي.",
                'OPENING_BALANCE_ALREADY_POSTED',
            );
        }

        $supplier->loadMissing('account');
        $supplierCode = $supplier->account?->account_code;

        if ($supplierCode === null) {
            throw new LedgerRuleException(
                "المورد «{$supplier->name}» غير مربوط بحساب في شجرة الحسابات؛ اربطه بحساب من شاشة تعديل المورد أولاً.",
                'SUPPLIER_ACCOUNT_REQUIRED',
            );
        }

        $value = abs($amount);
        $supplierSide = $amount > 0 ? 'credit' : 'debit';
        $equitySide = $amount > 0 ? 'debit' : 'credit';
        $memo = "رصيد افتتاحي — {$supplier->name}";

        return $this->accountingService->postJournal(
            description: $memo,
            lines: [
                [
                    'account_code' => $supplierCode,
                    'operating_unit_id' => $supplier->operating_unit_id,
                    'memo' => $memo,
                    $supplierSide => $value,
                ],
                [
                    'account_code' => LedgerAccounts::OPENING_BALANCES,
                    'operating_unit_id' => $supplier->operating_unit_id,
                    'memo' => $memo,
                    $equitySide => $value,
                ],
            ],
            sourceType: self::SOURCE_TYPE,
            sourceId: $supplier->id,
            userId: $user?->id,
            entryDate: $entryDate,
            entryType: JournalEntryType::Opening,
        );
    }
}
