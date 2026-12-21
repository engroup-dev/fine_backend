<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\ProductionBatch;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\TreasuryVoucher;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\Support\RolePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * User notes, Dec 20 2026.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Africa/Tripoli'));

    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Blueprint', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $this->makeUnit = fn (string $name, string $code) => OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => $name, 'code' => $code, 'unit_type' => 'manufactory', 'status' => 'active',
    ]);
    $this->unit = ($this->makeUnit)('Furniture', 'FURN-01');
    $this->foamUnit = ($this->makeUnit)('Foam Plant', 'FOAM-01');

    $this->owner = User::factory()->create(['must_change_password' => false]);
    $role = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'owner']);
    RolePermissions::grantDefaults($role);
    UserRole::create(['user_id' => $this->owner->id, 'role_id' => $role->id, 'operating_unit_id' => null]);
    $this->api = fn () => $this->actingAs($this->owner)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);

    $this->warehouse = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Furniture Store', 'code' => 'WH-FURN']);
});

test('a stock lot carries its batch status even when another unit ran the batch', function () {
    // Note 3: blocks moved from the foam unit keep their batch. A furniture user
    // cannot list the foam unit's batches, so the lot itself says whether its
    // batch is closed (the backend draws it either way).
    $item = InventoryItem::create(['name' => 'Foam Block', 'code' => 'FB-1', 'item_type' => 'foam_block', 'unit_of_measure' => 'm3']);
    $closed = ProductionBatch::create([
        'operating_unit_id' => $this->foamUnit->id, 'operation_number' => 301, 'bun_width_m' => 2.4, 'status' => 'closed',
    ]);
    $open = ProductionBatch::create([
        'operating_unit_id' => $this->foamUnit->id, 'operation_number' => 302, 'bun_width_m' => 2.4, 'status' => 'graded',
    ]);
    $makeLot = fn (string $lotNumber, ?string $batchId) => StockLot::create([
        'inventory_item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'production_batch_id' => $batchId,
        'lot_number' => $lotNumber, 'quantity' => 1, 'unit_cost' => 10, 'status' => 'available',
    ]);
    $makeLot('XFER-1', $closed->id);
    $makeLot('XFER-2', $open->id);
    $makeLot('PLAIN-1', null);

    $lots = collect(($this->api)()->getJson("/api/v1/stock-lots?inventory_item_id={$item->id}&status=available&per_page=100")
        ->assertOk()->json('data'))->keyBy('lot_number');

    expect($lots['XFER-1']['production_batch']['status'])->toBe('closed')
        ->and($lots['XFER-2']['production_batch']['status'])->toBe('graded')
        ->and($lots['PLAIN-1']['production_batch'])->toBeNull();
});

test('a voucher keeps the number of its paper document, cash or bank', function () {
    // Note 7: optional, searchable, and written into the journal description.
    $treasury = linkedTreasury($this->unit, '121101');
    $body = [
        'kind' => 'receipt', 'cash_account_id' => $treasury->id, 'counter_account_code' => '42',
        'amount' => 250, 'description' => 'Cash sale', 'operating_unit_id' => $this->unit->id,
    ];

    $voucher = ($this->api)()->postJson('/api/v1/treasury-vouchers', [...$body, 'document_number' => 'INV-7734'])
        ->assertCreated()
        ->assertJsonPath('data.document_number', 'INV-7734')
        ->json('data');

    expect(JournalEntry::find($voucher['journal_entry_id'])->description)->toContain('رقم المستند: INV-7734')
        ->and(TreasuryVoucher::find($voucher['id'])->description)->toBe('Cash sale');

    ($this->api)()->getJson('/api/v1/treasury-vouchers?search=7734')->assertOk()->assertJsonCount(1, 'data');

    // Not required, and the same number may appear on a second voucher.
    ($this->api)()->postJson('/api/v1/treasury-vouchers', $body)->assertCreated()->assertJsonPath('data.document_number', null);
    ($this->api)()->postJson('/api/v1/treasury-vouchers', [...$body, 'document_number' => 'INV-7734'])->assertCreated();
});

test('an account summary lists each sub-account with opening, period movement and closing', function () {
    // Note 2: the «إجمالي» statement — one row per direct child, rolled up.
    $banks = Account::where('account_code', '1212')->firstOrFail();
    $child = fn (string $code, Account $parent) => Account::create([
        'chart_of_accounts_id' => $parent->chart_of_accounts_id, 'account_code' => $code, 'name' => "Bank {$code}",
        'type' => 'asset', 'parent_account_id' => $parent->id, 'currency' => 'LYD',
    ]);
    $child('121201', $banks);
    $group = $child('121205', $banks);
    $child('1212051', $group);

    $entry = fn (string $date, array $lines) => ($this->api)()->postJson('/api/v1/journal-entries', [
        'description' => 'Test', 'entry_date' => $date, 'lines' => $lines,
    ])->assertCreated();
    $entry('2026-12-01', [['account_code' => '121201', 'debit' => 1000], ['account_code' => '34', 'credit' => 1000]]);
    $entry('2026-12-01', [['account_code' => '1212051', 'debit' => 300], ['account_code' => '34', 'credit' => 300]]);
    $entry('2026-12-10', [['account_code' => '42', 'debit' => 100], ['account_code' => '1212051', 'credit' => 100]]);

    $report = ($this->api)()->getJson("/api/v1/accounts/{$banks->id}/summary?from=2026-12-05&to=2026-12-31&company_wide=1")
        ->assertOk()->json();

    $rows = collect($report['rows'])->keyBy('account_code');
    expect(collect($report['rows'])->pluck('account_code')->all())->toBe(['121201', '121205'])
        ->and((float) $rows['121201']['opening_balance'])->toBe(1000.0)
        ->and((float) $rows['121201']['closing_balance'])->toBe(1000.0)
        ->and((float) $rows['121205']['opening_balance'])->toBe(300.0)
        ->and((float) $rows['121205']['period_credit'])->toBe(100.0)
        ->and((float) $rows['121205']['closing_balance'])->toBe(200.0)
        ->and((float) $report['totals']['closing_debit'])->toBe(1200.0)
        ->and($report['account']['account_code'])->toBe('1212');

    // The leaf view goes down to every leaf instead.
    $leaves = ($this->api)()->getJson("/api/v1/accounts/{$banks->id}/summary?view=leaf&company_wide=1")->assertOk()->json('rows');
    expect(collect($leaves)->pluck('account_code')->all())->toBe(['121201', '1212051']);
});
