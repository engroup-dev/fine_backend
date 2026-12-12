<?php

declare(strict_types=1);

use App\Enums\JournalEntryType;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\Role;
use App\Models\TreasuryVoucher;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AccountingService;
use App\Support\RolePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * User notes, Dec 10 2026: bank openings posted by hand count as openings and
 * open the year for the 1212 header; bank vouchers carry the bank's
 * transaction number; a voucher shows the party's ledger balance.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00', 'Africa/Tripoli'));

    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Blueprint', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $this->unit = OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => 'Foam Plant', 'code' => 'FOAM-01', 'unit_type' => 'manufactory', 'status' => 'active',
    ]);

    $this->owner = User::factory()->create(['must_change_password' => false]);
    $role = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'owner']);
    RolePermissions::grantDefaults($role);
    UserRole::create(['user_id' => $this->owner->id, 'role_id' => $role->id, 'operating_unit_id' => null]);
    $this->api = fn () => $this->actingAs($this->owner)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);

    $banks = Account::where('account_code', '1212')->firstOrFail();
    $this->makeBank = fn (string $code) => Account::create([
        'chart_of_accounts_id' => $banks->chart_of_accounts_id, 'account_code' => $code, 'name' => "Bank {$code}",
        'type' => 'asset', 'parent_account_id' => $banks->id, 'currency' => 'LYD',
    ]);
    ($this->makeBank)('121201');
    ($this->makeBank)('121202');

    $this->bankTreasury = linkedTreasury($this->unit, '121201', CashAccount::KIND_BANK);
    $this->cashTreasury = linkedTreasury($this->unit, '121101');

    $this->manualEntry = fn (array $lines, array $extra = []) => ($this->api)()->postJson('/api/v1/journal-entries', [
        'description' => 'رصيد أول المدة',
        'entry_date' => '2026-12-10',
        'lines' => $lines,
        ...$extra,
    ]);
});

test('a manual entry against 34 is filed as an opening entry; an explicit adjustment stays one', function () {
    $opening = ($this->manualEntry)([
        ['account_code' => '121201', 'debit' => 1000],
        ['account_code' => '34', 'credit' => 1000],
    ])->assertCreated()->json('id');

    $adjustment = ($this->manualEntry)([
        ['account_code' => '121202', 'debit' => 50],
        ['account_code' => '34', 'credit' => 50],
    ], ['entry_type' => 'adjustment'])->assertCreated()->json('id');

    $plain = ($this->manualEntry)([
        ['account_code' => '121202', 'debit' => 20],
        ['account_code' => '42', 'credit' => 20],
    ])->assertCreated()->json('id');

    expect(JournalEntry::find($opening)->entry_type)->toBe(JournalEntryType::Opening)
        ->and(JournalEntry::find($adjustment)->entry_type)->toBe(JournalEntryType::Adjustment)
        ->and(JournalEntry::find($plain)->entry_type)->toBe(JournalEntryType::Manual);
});

test('past manual openings against 34 are reclassified by the migration and nothing else moves', function () {
    $accounting = app(AccountingService::class);
    $old = $accounting->postJournal('رصيد أول المدة', [
        ['account_code' => '121201', 'debit' => 700],
        ['account_code' => '34', 'credit' => 700],
    ], isManual: true, entryDate: '2026-12-08');
    $other = $accounting->postJournal('تسوية', [
        ['account_code' => '121201', 'debit' => 5],
        ['account_code' => '42', 'credit' => 5],
    ], isManual: true, entryDate: '2026-12-08');

    expect($old->entry_type)->toBe(JournalEntryType::Manual);

    (require database_path('migrations/2026_12_12_100000_reclassify_manual_opening_entries.php'))->up();

    expect($old->fresh()->entry_type)->toBe(JournalEntryType::Opening)
        ->and($other->fresh()->entry_type)->toBe(JournalEntryType::Manual)
        ->and((float) $old->fresh()->lines()->sum('debit'))->toBe(700.0);
});

test('the year opening of a header account counts opening entries posted on the go-live date', function () {
    ($this->manualEntry)([
        ['account_code' => '121201', 'debit' => 1000],
        ['account_code' => '34', 'credit' => 1000],
    ])->assertCreated();
    ($this->manualEntry)([
        ['account_code' => '121202', 'debit' => 400],
        ['account_code' => '34', 'credit' => 400],
    ], ['entry_type' => 'opening'])->assertCreated();
    // An ordinary movement inside the year is not part of the opening.
    ($this->manualEntry)([
        ['account_code' => '121202', 'debit' => 30],
        ['account_code' => '42', 'credit' => 30],
    ])->assertCreated();

    $banks = Account::where('account_code', '1212')->value('id');
    $data = ($this->api)()->getJson("/api/v1/accounts/{$banks}?company_wide=1")->assertOk()->json('data');

    expect((float) $data['fiscal_year_opening_balance'])->toBe(1400.0)
        ->and((float) $data['balance'])->toBe(1430.0);
});

test('a voucher on a bank account needs the bank transaction number, which it keeps and can be searched by', function () {
    $body = [
        'kind' => 'receipt', 'counter_account_code' => '42', 'amount' => 250,
        'description' => 'Transfer in', 'operating_unit_id' => $this->unit->id,
    ];

    ($this->api)()->postJson('/api/v1/treasury-vouchers', [...$body, 'cash_account_id' => $this->bankTreasury->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'BANK_REFERENCE_REQUIRED');

    $voucher = ($this->api)()->postJson('/api/v1/treasury-vouchers', [
        ...$body, 'cash_account_id' => $this->bankTreasury->id, 'bank_reference' => 'TRX-55821',
    ])->assertCreated()->assertJsonPath('data.bank_reference', 'TRX-55821')->json('data');

    expect(JournalEntry::find($voucher['journal_entry_id'])->description)->toContain('TRX-55821')
        ->and(TreasuryVoucher::find($voucher['id'])->description)->toBe('Transfer in');

    ($this->api)()->getJson('/api/v1/treasury-vouchers?search=55821')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // A desktop build from before the field existed is not held to it.
    ($this->api)()->withHeaders(['X-Desktop-Version' => '1.0.59'])
        ->postJson('/api/v1/treasury-vouchers', [...$body, 'cash_account_id' => $this->bankTreasury->id])
        ->assertCreated();
    ($this->api)()->withHeaders(['X-Desktop-Version' => '1.0.60'])
        ->postJson('/api/v1/treasury-vouchers', [...$body, 'cash_account_id' => $this->bankTreasury->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'BANK_REFERENCE_REQUIRED');

    // A cash treasury needs none.
    ($this->api)()->postJson('/api/v1/treasury-vouchers', [...$body, 'cash_account_id' => $this->cashTreasury->id])
        ->assertCreated();
});

test('a voucher shows the customer ledger balance as of its date, however the customer was named', function () {
    $receivables = Account::where('account_code', '122')->firstOrFail();
    $own = Account::create([
        'chart_of_accounts_id' => $receivables->chart_of_accounts_id, 'account_code' => '122001', 'name' => 'Benghazi Trading',
        'type' => 'asset', 'parent_account_id' => $receivables->id, 'currency' => 'LYD',
    ]);
    $client = Client::create([
        'entity_id' => Entity::create(['entity_type' => 'organization', 'name' => 'Benghazi Trading'])->id,
        'operating_unit_id' => $this->unit->id, 'account_id' => $own->id, 'credit_limit' => 0, 'current_balance' => 0,
    ]);

    // He owed 1,000 from an earlier invoice.
    app(AccountingService::class)->postJournal('Invoice', [
        ['account_code' => '122001', 'debit' => 1000, 'client_id' => $client->id, 'operating_unit_id' => $this->unit->id],
        ['account_code' => '42', 'credit' => 1000, 'operating_unit_id' => $this->unit->id],
    ], entryDate: '2026-12-01');

    // Paid 300, named as the account rather than the client.
    $voucher = ($this->api)()->postJson('/api/v1/treasury-vouchers', [
        'kind' => 'receipt', 'cash_account_id' => $this->cashTreasury->id, 'counter_account_code' => '122001',
        'amount' => 300, 'voucher_date' => '2026-12-05', 'description' => 'Part payment', 'operating_unit_id' => $this->unit->id,
    ])->assertCreated()->json('data.id');

    // A later payment does not change what the earlier voucher shows.
    ($this->api)()->postJson('/api/v1/treasury-vouchers', [
        'kind' => 'receipt', 'cash_account_id' => $this->cashTreasury->id, 'client_id' => $client->id,
        'amount' => 100, 'voucher_date' => '2026-12-11', 'description' => 'More', 'operating_unit_id' => $this->unit->id,
    ])->assertCreated();

    ($this->api)()->getJson("/api/v1/treasury-vouchers/{$voucher}")
        ->assertOk()
        ->assertJsonPath('data.party_balance.party', 'client')
        ->assertJsonPath('data.party_balance.as_of', '2026-12-05')
        ->assertJsonPath('data.party_balance.balance', 700);

    // A voucher against an ordinary account carries no party balance.
    $plain = ($this->api)()->postJson('/api/v1/treasury-vouchers', [
        'kind' => 'receipt', 'cash_account_id' => $this->cashTreasury->id, 'counter_account_code' => '42',
        'amount' => 10, 'description' => 'Other', 'operating_unit_id' => $this->unit->id,
    ])->assertCreated()->json('data.id');

    ($this->api)()->getJson("/api/v1/treasury-vouchers/{$plain}")
        ->assertOk()
        ->assertJsonPath('data.party_balance', null);
});
