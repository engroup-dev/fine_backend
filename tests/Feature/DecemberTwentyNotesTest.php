<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\ProductionBatch;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\Supplier;
use App\Models\TreasuryVoucher;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\Services\CoaLinkService;
use App\Support\RolePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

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

test('the creditors statement reads each supplier account from the ledger, manual entries included', function () {
    // Note 1: «كشف حساب الدائنين» like the debtors one. A manual entry on the
    // supplier's account counts (the document-based statement missed it).
    $coa = app(CoaLinkService::class);
    $timber = Supplier::create([
        'name' => 'مورد الأخشاب', 'operating_unit_id' => $this->unit->id, 'default_currency' => 'LYD',
        'account_id' => $coa->provisionNextSubAccount('221', 'مورد - الأخشاب', $this->company->id),
    ]);
    $fabric = Supplier::create([
        'name' => 'مورد الأقمشة', 'operating_unit_id' => $this->unit->id, 'default_currency' => 'LYD',
        'account_id' => $coa->provisionNextSubAccount('221', 'مورد - الأقمشة', $this->company->id),
    ]);
    Supplier::create(['name' => 'مورد بلا حساب', 'operating_unit_id' => $this->unit->id, 'default_currency' => 'LYD']);
    $timberCode = Account::whereKey($timber->account_id)->value('account_code');

    ($this->api)()->postJson("/api/v1/suppliers/{$timber->id}/opening-balance", ['amount' => 5000, 'entry_date' => '2026-10-01'])->assertCreated();
    $entry = fn (string $date, array $lines) => ($this->api)()->postJson('/api/v1/journal-entries', [
        'description' => 'Manual', 'entry_date' => $date, 'lines' => $lines,
    ])->assertCreated();
    $entry('2026-12-05', [['account_code' => '52', 'debit' => 1200], ['account_code' => $timberCode, 'credit' => 1200]]);
    $entry('2026-12-10', [['account_code' => $timberCode, 'debit' => 2000], ['account_code' => '121101', 'credit' => 2000]]);
    $entry('2026-12-12', [['account_code' => '52', 'debit' => 300], ['account_code' => '21', 'credit' => 300]]);

    $report = ($this->api)()->getJson('/api/v1/reports/creditor-statements?from=2026-12-01&to=2026-12-21&company_wide=1&include_other=1')
        ->assertOk()->json();

    expect($report['creditors'])->toHaveCount(1);
    $section = $report['creditors'][0];
    expect($section['supplier']['name'])->toBe('مورد الأخشاب')
        ->and((float) $section['opening_balance'])->toBe(5000.0)
        ->and((float) $section['total_credit'])->toBe(1200.0)
        ->and((float) $section['total_debit'])->toBe(2000.0)
        ->and((float) $section['closing_balance'])->toBe(4200.0)
        ->and(collect($section['lines'])->pluck('running_balance')->map(fn ($v) => (float) $v)->all())->toBe([6200.0, 4200.0])
        // FIFO: the 2,000 payment settles the October opening first.
        ->and((float) $section['aging']['days_61_90'])->toBe(3000.0)
        ->and((float) $section['aging']['current'])->toBe(1200.0)
        ->and((float) $section['overdue_amount'])->toBe(3000.0)
        ->and((float) $report['totals']['closing'])->toBe(4200.0);

    // The generic creditors account is listed on its own; the supplier with no account is named.
    expect(collect($report['other_accounts'])->pluck('account.account_code')->all())->toBe(['21'])
        ->and((float) $report['other_accounts'][0]['closing_balance'])->toBe(300.0)
        ->and(collect($report['unlinked_suppliers'])->pluck('name')->all())->toBe(['مورد بلا حساب']);

    // A supplier filter, and the fabric supplier (no lines) stays out.
    $one = ($this->api)()->getJson("/api/v1/reports/creditor-statements?from=2026-12-01&to=2026-12-21&company_wide=1&supplier_ids[]={$fabric->id}")
        ->assertOk()->json();
    expect($one['creditors'])->toBe([])->and($one['other_accounts'])->toBe([]);

    // The supplier statement and balance now come from the same ledger.
    $statement = ($this->api)()->getJson("/api/v1/reports/partner-statement?party_type=supplier&party_id={$timber->id}&from=2026-12-01&to=2026-12-21&company_wide=1")
        ->assertOk()->json();
    expect((float) $statement['opening_balance'])->toBe(5000.0)
        ->and((float) $statement['closing_balance'])->toBe(4200.0)
        ->and(collect($statement['transactions'])->pluck('document_type')->all())->toBe(['journal_entry', 'journal_entry']);

    $row = collect(($this->api)()->getJson('/api/v1/reports/partner-balances?type=suppliers&company_wide=1')->assertOk()->json('rows'))
        ->firstWhere('id', $timber->id);
    expect((float) $row['net_balance'])->toBe(4200.0)
        ->and((float) $row['opening_balance'])->toBe(5000.0);
});

test('the movement summary gives every material its opening, in, out and closing with values', function () {
    // Note 4: a per-material in/out report. Assembly consumption used to read
    // as «cutting» and returns as «other».
    $wood = InventoryItem::create(['name' => 'Beech Wood', 'code' => 'WD-1', 'item_type' => 'raw_material', 'unit_of_measure' => 'm']);
    $glue = InventoryItem::create(['name' => 'Glue', 'code' => 'GL-1', 'item_type' => 'raw_material', 'unit_of_measure' => 'kg']);
    InventoryItem::create(['name' => 'Idle Item', 'code' => 'ID-1', 'item_type' => 'raw_material', 'unit_of_measure' => 'pc']);
    $lot = StockLot::create([
        'inventory_item_id' => $wood->id, 'warehouse_id' => $this->warehouse->id, 'lot_number' => 'WD-L1',
        'quantity' => 0, 'unit_cost' => 10, 'status' => 'available',
    ]);
    $move = fn (string $at, string $type, float $delta, float $cost, string $reason, ?string $ref = null, string $sku = 'WD-1') => InventoryMovement::forceCreate([
        'id' => (string) Str::uuid(), 'operating_unit_id' => $this->unit->id, 'stock_lot_id' => $sku === 'WD-1' ? $lot->id : null,
        $delta >= 0 ? 'to_warehouse_id' : 'from_warehouse_id' => $this->warehouse->id,
        'sku' => $sku, 'movement_type' => $type, 'quantity_delta' => $delta, 'unit_cost' => $cost,
        'reason' => $reason, 'reference_document_type' => $ref, 'created_at' => $at, 'updated_at' => $at,
    ]);
    $move('2026-11-20 09:00:00', 'intake', 100, 10, 'purchase_cash');
    $move('2026-12-05 09:00:00', 'intake', 50, 12, 'purchase_credit');
    $move('2026-12-06 09:00:00', 'consumption', -30, 10, 'furniture_assembly', 'AssemblyOrder');
    $move('2026-12-07 09:00:00', 'sale_return', 5, 10, 'sales_return', 'SalesReturn');
    $move('2026-12-08 09:00:00', 'intake', 20, 4, 'opening_balance', null, 'GL-1');

    $report = ($this->api)()->getJson('/api/v1/inventory/movement-summary?from=2026-12-01&to=2026-12-21&company_wide=1')
        ->assertOk()->json();

    $rows = collect($report['items'])->keyBy(fn ($row) => $row['item']['code']);
    expect($rows->keys()->sort()->values()->all())->toBe(['GL-1', 'WD-1']);
    $wood = $rows['WD-1'];
    expect((float) $wood['opening_qty'])->toBe(100.0)
        ->and((float) $wood['opening_value'])->toBe(1000.0)
        ->and((float) $wood['in_qty'])->toBe(55.0)
        ->and((float) $wood['in_value'])->toBe(650.0)
        ->and((float) $wood['out_qty'])->toBe(30.0)
        ->and((float) $wood['out_value'])->toBe(300.0)
        ->and((float) $wood['closing_qty'])->toBe(125.0)
        ->and((float) $wood['closing_value'])->toBe(1350.0)
        ->and(array_map('floatval', $wood['in_by_group']))->toEqual(['purchase receipt' => 50.0, 'sale return' => 5.0])
        ->and(array_map('floatval', $wood['out_by_group']))->toEqual(['production consumption' => 30.0])
        ->and(array_map('floatval', $rows['GL-1']['in_by_group']))->toEqual(['opening balance' => 20.0])
        ->and($report['group_labels']['production consumption'])->toBe('صرف للإنتاج');

    // The item card names the same movements.
    $card = ($this->api)()->getJson("/api/v1/inventory/items/{$wood['item']['id']}/movement-card?from=2026-12-01&to=2026-12-21&company_wide=1")
        ->assertOk()->json();
    expect(collect($card['rows'])->pluck('group_label')->all())->toBe(['استلام مشتريات', 'صرف للإنتاج', 'مرتجع مبيعات'])
        ->and((float) $card['opening_value'])->toBe(1000.0)
        ->and((float) $card['closing_value'])->toBe(1350.0)
        ->and((float) $card['totals']['in_value'])->toBe(650.0);
});

test('a batch of journal entries posts all together or none at all', function () {
    // Note 6: several entries in one window. All or nothing, through the same
    // path as one entry (34 still files as an opening entry).
    $batch = fn (array $entries) => ($this->api)()->postJson('/api/v1/journal-entries/batch', ['entries' => $entries]);

    $ok = $batch([
        ['description' => 'Rent', 'entry_date' => '2026-12-10', 'lines' => [
            ['account_code' => '52', 'debit' => 900], ['account_code' => '121101', 'credit' => 900],
        ]],
        ['description' => 'Bank opening', 'entry_date' => '2026-12-01', 'lines' => [
            ['account_code' => '121101', 'debit' => 5000], ['account_code' => '34', 'credit' => 5000],
        ]],
        ['description' => 'Compound', 'entry_date' => '2026-12-11', 'lines' => [
            ['account_code' => '52', 'debit' => 300], ['account_code' => '42', 'credit' => 100], ['account_code' => '121101', 'credit' => 200],
        ]],
    ])->assertCreated()->json();

    expect($ok['count'])->toBe(3)
        ->and(JournalEntry::count())->toBe(3)
        ->and(JournalEntry::where('description', 'Bank opening')->value('entry_type')->value)->toBe('opening');

    // The second entry does not balance: nothing of this batch is posted.
    $refused = $batch([
        ['description' => 'Fine', 'lines' => [['account_code' => '52', 'debit' => 50], ['account_code' => '121101', 'credit' => 50]]],
        ['description' => 'Broken', 'lines' => [['account_code' => '52', 'debit' => 50], ['account_code' => '121101', 'credit' => 40]]],
    ])->assertStatus(422)->json();

    expect($refused['entry_index'])->toBe(1)
        ->and($refused['message'])->toStartWith('القيد رقم 2:')
        ->and(JournalEntry::count())->toBe(3);

    // A header account is refused by validation, naming the entry's line.
    $batch([
        ['description' => 'Header', 'lines' => [['account_code' => '12', 'debit' => 10], ['account_code' => '121101', 'credit' => 10]]],
    ])->assertStatus(422)->assertJsonValidationErrors(['entries.0.lines.0.account_code']);
});
