<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Http\Controllers\Controller;
use App\Services\PayablesLedgerService;
use App\Support\CreditorStatementFilters;
use App\Support\CurrentUnitContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * كشف حساب الدائنين (user note, Dec 20, 2026): each supplier's payable
 * account from the ledger, with the same access as the debtors statement.
 */
final class CreditorStatementController extends Controller
{
    use ResolvesReportScope;

    public function __construct(
        private readonly PayablesLedgerService $ledger,
        private readonly CurrentUnitContext $unitContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'supplier_ids' => ['sometimes', 'array'],
            'supplier_ids.*' => ['uuid'],
            'min_balance' => ['sometimes', 'nullable', 'numeric'],
            'include_other' => ['sometimes', 'boolean'],
            'company_wide' => ['sometimes', 'boolean'],
            'operating_unit_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return response()->json($this->ledger->creditorStatements(new CreditorStatementFilters(
            from: Carbon::parse($validated['from'])->toDateString(),
            to: Carbon::parse($validated['to'])->toDateString(),
            operatingUnitId: $this->resolveReportUnitId($request, $this->unitContext),
            supplierIds: array_values($validated['supplier_ids'] ?? []),
            minBalance: isset($validated['min_balance']) ? (float) $validated['min_balance'] : null,
            includeOther: $request->boolean('include_other'),
        )));
    }
}
