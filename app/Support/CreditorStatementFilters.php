<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Filters for the creditor statements report (كشف حساب الدائنين).
 *
 * Dates are Y-m-d strings matched against journal_entries.entry_date. The
 * unit filter applies to journal lines; the minimum balance to a supplier's
 * closing balance.
 */
final readonly class CreditorStatementFilters
{
    /**
     * @param  list<string>  $supplierIds
     */
    public function __construct(
        public string $from,
        public string $to,
        public ?string $operatingUnitId = null,
        public array $supplierIds = [],
        public ?float $minBalance = null,
        public bool $includeOther = false,
    ) {}
}
