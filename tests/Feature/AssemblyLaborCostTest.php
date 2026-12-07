<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\CashAccount;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\JournalLine;
use App\Models\LaborRoleRate;
use App\Models\OperatingUnit;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * User note (Dec 2026): selling a salon must show what it cost — foam,
 * fabric, sewing and auxiliary materials. Labour logged on the assembly order
 * joins the product's cost (DR 1134 / CR 58), and a sale's cost breaks down
 * into the assembly's materials by category and labour by role.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-06 10:00:00');
    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Furniture', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $this->unit = OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => 'Furniture', 'unit_type' => 'furniture', 'currency' => 'LYD', 'status' => 'active',
    ]);
    seedUnitAccounts($this->unit);
    linkRevenueAccount($this->unit, '40203');

    $this->components = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Components']);
    $this->finished = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Finished']);

    $this->owner = User::factory()->create(['must_change_password' => false]);
    $role = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'Owner']);
    UserRole::create(['user_id' => $this->owner->id, 'role_id' => $role->id, 'operating_unit_id' => null]);
    $this->api = fn () => $this->actingAs($this->owner)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);

    $foamCat = ItemCategory::create(['name' => 'إسفنج', 'code' => 'FOAM']);
    $fabricCat = ItemCategory::create(['name' => 'قماش', 'code' => 'FAB']);
    $this->salon = InventoryItem::create(['name' => 'صالون هرمي', 'code' => 'SAL-1', 'item_type' => 'furniture_finished_good', 'unit_of_measure' => 'piece']);
    $this->seat = InventoryItem::create(['name' => 'Seat foam 28', 'code' => 'F28', 'item_type' => 'raw_material', 'unit_of_measure' => 'piece', 'category_id' => $foamCat->id]);
    $this->back = InventoryItem::create(['name' => 'Back foam 20', 'code' => 'F20', 'item_type' => 'raw_material', 'unit_of_measure' => 'piece', 'category_id' => $foamCat->id]);
    $this->fabric = InventoryItem::create(['name' => 'Velvet', 'code' => 'VEL', 'item_type' => 'raw_material', 'unit_of_measure' => 'meter', 'category_id' => $fabricCat->id]);

    $lot = fn (InventoryItem $item, float $qty, float $cost) => StockLot::create([
        'inventory_item_id' => $item->id, 'warehouse_id' => $this->components->id,
        'lot_number' => 'L-'.$item->code, 'quantity' => $qty, 'unit_cost' => $cost, 'status' => 'available',
    ]);
    $lot($this->seat, 10, 40);
    $lot($this->back, 10, 25);
    $lot($this->fabric, 50, 15);

    LaborRoleRate::create(['role' => 'خياط', 'hourly_rate' => 12, 'effective_from' => '2026-01-01']);
    LaborRoleRate::create(['role' => 'خياط', 'hourly_rate' => 15, 'effective_from' => '2026-12-01']);
    LaborRoleRate::create(['role' => 'منجد', 'hourly_rate' => 10, 'effective_from' => '2026-01-01']);

    // Two salons: 2 seats, 2 backs, 8 m fabric → 80 + 50 + 120 = 250 of materials.
    $this->order = ($this->api)()->postJson('/api/v1/assembly-orders', [
        'finished_item_id' => $this->salon->id, 'quantity' => 2, 'output_warehouse_id' => $this->finished->id,
        'lines' => [
            ['inventory_item_id' => $this->seat->id, 'quantity' => 2],
            ['inventory_item_id' => $this->back->id, 'quantity' => 2],
            ['inventory_item_id' => $this->fabric->id, 'quantity' => 8],
        ],
    ])->assertCreated()->json();

    $this->log = fn (array $body) => ($this->api)()->postJson("/api/v1/assembly-orders/{$this->order['id']}/labor-logs", $body);
});

test('labour logged at the role\'s rate on the work date joins the finished cost and credits applied labour', function () {
    // November hours at 12, December hours at 15: the rate is a snapshot of the work date.
    ($this->log)(['role' => 'خياط', 'work_date' => '2026-11-30', 'hours' => 2])->assertCreated();
    ($this->log)(['role' => 'خياط', 'work_date' => '2026-12-05', 'hours' => 4])->assertCreated();
    $draft = ($this->log)(['role' => 'منجد', 'work_date' => '2026-12-05', 'hours' => 3])->assertCreated()->json();

    // 24 + 60 + 30 = 114 of labour.
    expect((float) $draft['summary']['labor_cost'])->toBe(114.0)
        ->and($draft['labor_logs'])->toHaveCount(3)
        ->and((float) $draft['labor_logs'][0]['hourly_rate'])->toBe(12.0);

    $done = ($this->api)()->postJson("/api/v1/assembly-orders/{$this->order['id']}/complete")->assertOk()->json();

    expect((float) $done['total_cost'])->toBe(364.0)
        ->and((float) $done['summary']['labor_cost'])->toBe(114.0)
        ->and((float) $done['summary']['materials_cost'])->toBe(250.0)
        ->and((float) $done['summary']['unit_cost'])->toBe(182.0);

    $sum = fn (string $code, string $side) => (float) JournalLine::query()
        ->whereHas('journalEntry', fn ($q) => $q->where('source_document_id', $this->order['id']))
        ->where('account_id', Account::where('account_code', $code)->value('id'))
        ->sum($side);

    expect($sum('1134', 'debit'))->toBe(364.0)
        ->and($sum('58', 'credit'))->toBe(114.0);
});

test('labour cannot be logged without a rate, or once the order is completed', function () {
    ($this->log)(['role' => 'نجار', 'work_date' => '2026-12-05', 'hours' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'LABOR_RATE_MISSING');

    ($this->api)()->postJson("/api/v1/assembly-orders/{$this->order['id']}/complete")->assertOk();

    ($this->log)(['role' => 'خياط', 'work_date' => '2026-12-05', 'hours' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_NOT_DRAFT');
});

test('a logged entry can be removed while the order is a draft', function () {
    $draft = ($this->log)(['role' => 'خياط', 'work_date' => '2026-12-05', 'hours' => 2])->assertCreated()->json();

    $after = ($this->api)()->deleteJson("/api/v1/assembly-orders/{$this->order['id']}/labor-logs/{$draft['labor_logs'][0]['id']}")
        ->assertOk()->json();

    expect($after['labor_logs'])->toBe([])
        ->and((float) $after['summary']['labor_cost'])->toBe(0.0);
});

test('a sale\'s cost breaks down into foam, fabric and sewing from the assembly that made it', function () {
    ($this->log)(['role' => 'خياط', 'work_date' => '2026-12-05', 'hours' => 4])->assertCreated(); // 60
    ($this->api)()->postJson("/api/v1/assembly-orders/{$this->order['id']}/complete")->assertOk();

    $drawer = CashAccount::create([
        'operating_unit_id' => $this->unit->id, 'name' => 'Drawer', 'kind' => 'cash',
        'account_id' => Account::where('account_code', '121102')->value('id'),
    ]);

    $sale = ($this->api)()->postJson('/api/v1/sales', [
        'payment_method' => 'cash', 'cash_account_id' => $drawer->id,
        'lines' => [['inventory_item_id' => $this->salon->id, 'quantity' => 1, 'unit_price' => 400]],
    ])->assertCreated()->json();

    $breakdown = ($this->api)()->getJson("/api/v1/reports/sale-cost-breakdown/{$sale['id']}")->assertOk()->json('data');

    $item = $breakdown['items'][0];
    $parts = collect($item['components'])->mapWithKeys(fn ($c) => [$c['label'] => (float) $c['total']]);

    // One salon: foam 40 + 25 = 65, fabric 4 × 15 = 60, sewing 60 / 2 = 30 → 155.
    expect((float) $item['total_cost'])->toBe(155.0)
        ->and($parts->all())->toBe(['إسفنج' => 65.0, 'قماش' => 60.0, 'أجور — خياط' => 30.0])
        ->and($item['assembly_orders'])->toBe([$this->order['number']])
        ->and((float) $breakdown['total_cost'])->toBe(155.0);
});
