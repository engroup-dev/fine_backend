<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Provisions 58 (أجور مباشرة محمّلة على الإنتاج) under 5 on existing databases.
 *
 * Payroll keeps debiting wage expense (57) for everything it pays. When a
 * furniture assembly order carries logged labour, that labour moves into the
 * finished goods' cost: DR 1134 / CR 58. 58 runs a credit balance against 57,
 * so the wages charged to products are not counted twice as expense.
 *
 * ChartOfAccountsSeeder lists it for fresh databases. A code that already
 * means something else is never repurposed: the migration stops and the owner
 * decides.
 */
return new class extends Migration
{
    private const CODE = '58';

    private const NAME = 'أجور مباشرة محمّلة على الإنتاج';

    public function up(): void
    {
        if (! Schema::hasTable('accounts') || Company::query()->doesntExist()) {
            return;
        }

        Account::query()->where('account_code', self::CODE)->get()->each(function (Account $existing): void {
            $isOurs = $existing->name === self::NAME
                && $existing->type === 'expense'
                && Account::query()->where('parent_account_id', $existing->id)->doesntExist();

            if (! $isOurs) {
                throw new RuntimeException(
                    'Account '.self::CODE." already exists as \"{$existing->name}\" ({$existing->type}); \"".self::NAME.'" needs that code. Renumber it, then migrate again.'
                );
            }
        });

        Account::query()->where('account_code', '5')->get()->each(function (Account $parent): void {
            Account::query()->firstOrCreate(
                ['chart_of_accounts_id' => $parent->chart_of_accounts_id, 'account_code' => self::CODE],
                [
                    'name' => self::NAME,
                    'type' => 'expense',
                    'currency' => $parent->currency,
                    'parent_account_id' => $parent->id,
                ],
            );
        });
    }

    public function down(): void
    {
        // The account may already carry postings.
    }
};
