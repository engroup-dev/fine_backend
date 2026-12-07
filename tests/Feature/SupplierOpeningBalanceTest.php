<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\CashAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AccountingService;
use App\Services\CoaLinkService;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setTime(12, 0));

    $this->company = Company::create(['name' => 'Fine Foam Mfg', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Blueprint', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $this->unit = OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => 'Procurement', 'code' => 'PROC-01', 'unit_type' => 'manufactory',
    ]);

    $this->owner = User::factory()->create(['must_change_password' => false]);
    $ownerRole = Role::create(['name' => 'Owner', 'slug' => 'owner']);
    UserRole::create(['user_id' => $this->owner->id, 'role_id' => $ownerRole->id, 'operating_unit_id' => null]);

    $this->buyer = User::factory()->create(['must_change_password' => false]);
    $buyerRole = Role::create(['name' => 'Procurement Manager', 'slug' => 'procurement-manager']);
    UserRole::create(['user_id' => $this->buyer->id, 'role_id' => $buyerRole->id, 'operating_unit_id' => $this->unit->id]);

    $accountId = app(CoaLinkService::class)->provisionNextSubAccount('221', 'مورد - الأخشاب', $this->company->id);
    $this->supplier = Supplier::create([
        'name' => 'مورد الأخشاب', 'operating_unit_id' => $this->unit->id,
        'default_currency' => 'LYD', 'account_id' => $accountId,
    ]);
    $this->accountCode = Account::whereKey($accountId)->value('account_code');

    $this->balances = fn () => collect($this->actingAs($this->owner)
        ->getJson('/api/v1/reports/partner-balances?type=suppliers')
        ->assertOk()
        ->json('rows'))->firstWhere('id', $this->supplier->id);
});

test('an opening payable posts once against opening balances and shows in the supplier balance', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 12000, 'entry_date' => now()->subDays(45)->toDateString()])
        ->assertCreated()
        ->assertJsonPath('data.opening_balance_posted', true);

    $entry = JournalEntry::with('lines.account')->sole();
    expect($entry->entry_type->value)->toBe('opening')
        ->and($entry->isBalanced())->toBeTrue()
        ->and((float) $entry->lines->firstWhere('account.account_code', $this->accountCode)->credit)->toBe(12000.0)
        ->and((float) $entry->lines->firstWhere('account.account_code', '34')->debit)->toBe(12000.0);

    $row = ($this->balances)();
    expect((float) $row['opening_balance'])->toBe(12000.0)
        ->and((float) $row['net_balance'])->toBe(12000.0)
        ->and($row['balance_type'])->toBe('credit')
        ->and((float) $row['aging']['days_31_60'])->toBe(12000.0);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 500])
        ->assertStatus(422)
        ->assertJsonPath('code', 'OPENING_BALANCE_ALREADY_POSTED');
});

test('a payment voucher to the supplier account pays the opening balance down', function () {
    $treasury = CashAccount::create([
        'operating_unit_id' => $this->unit->id, 'name' => 'Main box', 'kind' => 'cash',
        'account_id' => Account::where('account_code', '121104')->value('id'),
    ]);
    // Cash to pay with.
    app(AccountingService::class)->postJournal('Seed cash', [
        ['account_code' => '121104', 'debit' => 10000, 'operating_unit_id' => $this->unit->id],
        ['account_code' => '31', 'credit' => 10000, 'operating_unit_id' => $this->unit->id],
    ]);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 12000])
        ->assertCreated();

    $this->actingAs($this->owner)->postJson('/api/v1/treasury-vouchers', [
        'kind' => 'payment',
        'cash_account_id' => $treasury->id,
        'counter_account_code' => $this->accountCode,
        'amount' => 5000,
        'description' => 'دفعة من الرصيد القديم',
        'operating_unit_id' => $this->unit->id,
    ])->assertCreated();

    $row = ($this->balances)();
    expect((float) $row['net_balance'])->toBe(7000.0)
        ->and((float) $row['total_payments'])->toBe(5000.0);

    $statement = $this->actingAs($this->owner)
        ->getJson("/api/v1/reports/partner-statement?party_type=supplier&party_id={$this->supplier->id}")
        ->assertOk()
        ->json();

    expect(collect($statement['transactions'])->pluck('document_type')->all())->toBe(['opening_balance', 'payment_voucher'])
        ->and((float) $statement['closing_balance'])->toBe(7000.0);
});

test('a negative opening balance is an advance to the supplier', function () {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => -800])
        ->assertCreated();

    $row = ($this->balances)();
    expect((float) $row['net_balance'])->toBe(-800.0)
        ->and($row['balance_type'])->toBe('debit');
});

test('a supplier without its own account cannot take an opening balance', function () {
    $this->supplier->update(['account_id' => null]);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 100])
        ->assertStatus(422)
        ->assertJsonPath('code', 'SUPPLIER_ACCOUNT_REQUIRED');

    expect(JournalEntry::count())->toBe(0);
});

test('only the owner or an accounting manager posts a supplier opening balance', function () {
    $this->actingAs($this->buyer)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 100])
        ->assertForbidden()
        ->assertJsonPath('code', 'OPENING_BALANCE_FORBIDDEN');
});

test('the owner posts another unit\'s supplier opening balance while the navbar pins a different unit', function () {
    $other = OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $this->unit->blueprint_id,
        'name' => 'Showroom', 'code' => 'SHOW-01', 'unit_type' => 'showroom',
    ]);

    $this->actingAs($this->owner)
        ->withHeaders(['X-Operating-Unit-ID' => $other->id])
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 900])
        ->assertCreated();

    expect(JournalEntry::count())->toBe(1);
});

test('the supplier list says which suppliers already have their opening balance', function () {
    $listed = fn () => collect($this->actingAs($this->owner)->getJson('/api/v1/suppliers')->assertOk()->json('data'))
        ->firstWhere('id', $this->supplier->id)['opening_balance_posted'];

    expect($listed())->toBeFalse();

    $this->actingAs($this->owner)
        ->postJson("/api/v1/suppliers/{$this->supplier->id}/opening-balance", ['amount' => 50])
        ->assertCreated();

    expect($listed())->toBeTrue();
});
