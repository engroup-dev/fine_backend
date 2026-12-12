<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User note (Dec 10, 2026): bank and treasury opening balances were posted as
 * plain manual entries against 34 (أرصدة افتتاحية), so they never counted as
 * openings: not in the year's opening balance, not under the «افتتاحي»
 * filter. Any manual entry with a line on 34 is an opening entry; only its
 * type label changes — no amount, account or date moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        $entriesOnOpeningBalances = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.account_code', '34')
            ->select('journal_lines.journal_entry_id');

        DB::table('journal_entries')
            ->where('entry_type', 'manual')
            ->whereIn('id', $entriesOnOpeningBalances)
            ->update(['entry_type' => 'opening']);
    }

    /**
     * Nothing to undo safely: after the change a reclassified entry cannot be
     * told apart from one posted as «افتتاحي» on purpose.
     */
    public function down(): void {}
};
