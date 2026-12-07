<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\AssemblyOrder;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OperatingUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\Services\SaleCostBreakdownService;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Manufacturing invoice (voice note, Dec 2026): entered material prices set the
 * product cost, several products share it, and each material names its
 * warehouse.
 */
beforeEach(function (): void {
    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Factory', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $makeUnit = fn (string $name) => OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => $name, 'unit_type' => 'foam', 'currency' => 'LYD', 'status' => 'active',
    ]);
    $this->unit = $makeUnit('Factory');
    $this->otherUnit = $makeUnit('Other');
    seedUnitAccounts([$this->unit, $this->otherUnit]);

    $this->rawWarehouse = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Raw']);
    $this->secondWarehouse = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Raw 2']);
    $this->goodsWarehouse = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Goods']);
    $this->foreignWarehouse = Warehouse::create(['operating_unit_id' => $this->otherUnit->id, 'name' => 'Foreign']);

    $this->makeUser = function (string $slug, ?string $unitId): User {
        $user = User::factory()->create(['must_change_password' => false]);
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'operating_unit_id' => $unitId]);

        return $user;
    };
    $this->manager = ($this->makeUser)('foam-manager', $this->unit->id);

    $item = fn (string $code, string $type, string $uom, array $extra = []) => InventoryItem::create([
        'name' => $code, 'code' => $code, 'item_type' => $type, 'unit_of_measure' => $uom, ...$extra,
    ]);
    $this->item = $item;
    $this->glue = $item('GLUE', 'raw_material', 'kg');
    $this->mattress = $item('MAT', 'furniture_finished_good', 'piece');
    $this->pillow = $item('PIL', 'furniture_finished_good', 'piece');
    $this->compound = $item('CMP', 'raw_material', 'kg');

    $this->lot = fn (InventoryItem $item, float $quantity, float $unitCost, ?Warehouse $warehouse = null) => StockLot::create([
        'inventory_item_id' => $item->id, 'warehouse_id' => ($warehouse ?? $this->rawWarehouse)->id,
        'lot_number' => 'LOT-'.uniqid(), 'quantity' => $quantity, 'unit_cost' => $unitCost, 'status' => 'available',
    ]);

    $this->as = fn (User $user) => $this->actingAs($user)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);

    $this->output = fn (InventoryItem $item, float $quantity, array $extra = []) => [
        'inventory_item_id' => $item->id, 'quantity' => $quantity, 'warehouse_id' => $this->goodsWarehouse->id, ...$extra,
    ];
    $this->line = fn (float $quantity, array $extra = []) => ['inventory_item_id' => $this->glue->id, 'quantity' => $quantity, ...$extra];

    $this->create = fn (array $outputs, array $lines, ?User $user = null) => ($this->as)($user ?? $this->manager)
        ->postJson('/api/v1/assembly-orders', ['outputs' => $outputs, 'lines' => $lines]);

    $this->complete = fn (array $order) => ($this->as)($this->manager)->postJson("/api/v1/assembly-orders/{$order['id']}/complete");

    $this->build = fn (array $outputs, array $lines) => ($this->complete)(($this->create)($outputs, $lines)->assertCreated()->json())
        ->assertOk()->json();

    $this->sum = fn (string $orderId, string $code, string $side) => (float) JournalLine::query()
        ->whereHas('journalEntry', fn ($q) => $q->where('source_document_type', 'AssemblyOrder')->where('source_document_id', $orderId))
        ->where('account_id', Account::where('account_code', $code)->value('id'))
        ->sum($side);
});

test('the entered price costs the product and the difference goes to 52', function (float $price, float $total, float $credit52, float $debit52) {
    ($this->lot)($this->glue, 20, 10);

    $done = ($this->build)([($this->output)($this->mattress, 2)], [($this->line)(10, ['unit_price' => $price])]);

    expect((float) $done['total_cost'])->toBe($total)
        ->and((float) $done['outputs'][0]['unit_cost'])->toBe($total / 2)
        ->and((float) $done['summary']['materials_actual_cost'])->toBe(100.0)
        ->and((float) $done['summary']['variance'])->toBe($total - 100.0)
        ->and(($this->sum)($done['id'], '1134', 'debit'))->toBe($total)
        ->and(($this->sum)($done['id'], '111', 'credit'))->toBe(100.0)
        ->and(($this->sum)($done['id'], '52', 'credit'))->toBe($credit52)
        ->and(($this->sum)($done['id'], '52', 'debit'))->toBe($debit52);
})->with([
    'above actual' => [12.0, 120.0, 20.0, 0.0],
    'below actual' => [7.0, 70.0, 0.0, 30.0],
    'zero price' => [0.0, 0.0, 0.0, 100.0],
]);

test('a line without a price is costed at actual with no variance, also across lots', function () {
    ($this->lot)($this->glue, 4, 10);
    $this->travel(1)->minutes();
    ($this->lot)($this->glue, 10, 20);

    $done = ($this->build)([($this->output)($this->mattress, 1)], [($this->line)(6)]);

    expect((float) $done['total_cost'])->toBe(80.0)
        ->and((float) $done['summary']['variance'])->toBe(0.0)
        ->and(($this->sum)($done['id'], '52', 'debit') + ($this->sum)($done['id'], '52', 'credit'))->toBe(0.0);
});

test('a line split over lots keeps its price on every part', function () {
    ($this->lot)($this->glue, 4, 10);
    $this->travel(1)->minutes();
    ($this->lot)($this->glue, 10, 20);

    $done = ($this->build)([($this->output)($this->mattress, 1)], [($this->line)(6, ['unit_price' => 15])]);

    expect($done['lines'])->toHaveCount(2)
        ->and((float) $done['total_cost'])->toBe(90.0)
        ->and((float) $done['summary']['variance'])->toBe(10.0);
});

test('several products split the cost by quantity, with every unit costing the same', function () {
    ($this->lot)($this->glue, 100, 10);

    $done = ($this->build)(
        [($this->output)($this->mattress, 1), ($this->output)($this->pillow, 2)],
        [($this->line)(10)],
    );

    $outputs = collect($done['outputs']);
    $lotValue = StockLot::withoutGlobalScopes()->where('lot_number', 'like', 'FG-'.$done['number'].'%')->get()
        ->sum(fn (StockLot $lot) => (float) $lot->quantity * (float) $lot->unit_cost);

    expect($outputs->sum(fn ($o) => (float) $o['total_cost']))->toBe(100.0)
        ->and((float) $outputs[0]['total_cost'])->toBe(33.3333)
        ->and((float) $outputs[1]['total_cost'])->toBe(66.6667)
        ->and(round($lotValue, 4))->toBe(100.0)
        ->and(($this->sum)($done['id'], '1134', 'debit'))->toBe(100.0)
        ->and($outputs[0]['lots'][0]['lot_number'])->toBe('FG-'.$done['number'])
        ->and(collect($outputs[1]['lots'])->pluck('lot_number')->all())
        ->toBe(['FG-'.$done['number'].'-O2', 'FG-'.$done['number'].'-O2-2'])
        ->and($done['finished_item_id'])->toBe($this->mattress->id);
});

test('entered percentages split the cost and each product debits its own account', function () {
    ($this->lot)($this->glue, 100, 10);

    $done = ($this->build)(
        [
            ($this->output)($this->mattress, 1, ['cost_percent' => 75]),
            ($this->output)($this->compound, 5, ['cost_percent' => 25]),
        ],
        [($this->line)(10)],
    );

    expect(($this->sum)($done['id'], '1134', 'debit'))->toBe(75.0)
        ->and(($this->sum)($done['id'], '111', 'debit'))->toBe(25.0)
        ->and((float) $done['outputs'][1]['unit_cost'])->toBe(5.0);
});

test('products must be listed once, with percentages that make sense', function () {
    $lines = [($this->line)(1)];

    ($this->create)([($this->output)($this->mattress, 1), ($this->output)($this->mattress, 1)], $lines)
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_DUPLICATE_OUTPUT');

    ($this->create)([($this->output)($this->mattress, 1, ['cost_percent' => 60]), ($this->output)($this->pillow, 1, ['cost_percent' => 30])], $lines)
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_COST_PERCENT_INVALID');

    ($this->create)([($this->output)($this->mattress, 1, ['cost_percent' => 100]), ($this->output)($this->pillow, 1)], $lines)
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_COST_PERCENT_INVALID');

    ($this->create)([($this->output)($this->mattress, 1), ($this->output)($this->compound, 5)], $lines)
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_COST_PERCENT_REQUIRED');
});

test('a material is drawn from its chosen warehouse only', function () {
    $first = ($this->lot)($this->glue, 10, 10);
    $this->travel(1)->minutes();
    $second = ($this->lot)($this->glue, 3, 20, $this->secondWarehouse);

    $short = ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(5, ['warehouse_id' => $this->secondWarehouse->id])])
        ->assertCreated()->json();
    $details = ($this->complete)($short)->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK')->json();

    expect($details['message'])->toContain('Raw 2');

    ($this->build)([($this->output)($this->mattress, 1)], [($this->line)(2, ['warehouse_id' => $this->secondWarehouse->id])]);

    expect((float) $first->fresh()->quantity)->toBe(10.0)
        ->and((float) $second->fresh()->quantity)->toBe(1.0);

    ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(1, ['warehouse_id' => $this->secondWarehouse->id, 'stock_lot_id' => $first->id])])
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_LOT_REJECTED');
});

test('all warehouses belong to one unit, even for an owner with no unit chosen', function () {
    $owner = ($this->makeUser)('owner', null);

    $this->actingAs($owner)->postJson('/api/v1/assembly-orders', [
        'outputs' => [($this->output)($this->mattress, 1)],
        'lines' => [($this->line)(1, ['warehouse_id' => $this->foreignWarehouse->id])],
    ])->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_CROSS_UNIT');
});

test('container items are not produced here, and sized pieces need a size', function () {
    $barrelled = ($this->item)('OIL', 'raw_material', 'litre', ['primary_uom' => 'barrel', 'container_capacity' => 200]);
    $slice = ($this->item)('SLC', 'slice', 'piece');

    ($this->create)([($this->output)($barrelled, 200)], [($this->line)(1)])
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_OUTPUT_NOT_ALLOWED');

    ($this->create)([($this->output)($slice, 1)], [($this->line)(1)])
        ->assertStatus(422)->assertJsonPath('code', 'ASSEMBLY_OUTPUT_SIZE_REQUIRED');

    ($this->lot)($this->glue, 5, 10);
    ($this->build)([($this->output)($slice, 2, ['length_m' => 2, 'width_m' => 1, 'height_m' => 0.1])], [($this->line)(1)]);

    expect((float) StockLot::withoutGlobalScopes()->where('inventory_item_id', $slice->id)->value('length_m'))->toBe(2.0);

    // A container item can still be used up, entered in barrels.
    ($this->lot)($barrelled, 400, 1);
    $order = ($this->create)([($this->output)($this->mattress, 1)], [['inventory_item_id' => $barrelled->id, 'quantity' => 1, 'uom' => 'barrel']])
        ->assertCreated()->json();

    expect((float) $order['lines'][0]['quantity'])->toBe(200.0)
        ->and((float) $order['lines'][0]['uom_quantity'])->toBe(1.0);
});

test('a draft with every line priced reports its estimated materials', function () {
    $order = ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(3, ['unit_price' => 5])])->assertCreated()->json();

    expect((float) $order['summary']['estimated_materials_cost'])->toBe(15.0)
        ->and($order['summary']['total_cost'])->toBeNull()
        ->and(JournalEntry::where('source_document_type', 'AssemblyOrder')->exists())->toBeFalse();
});

test('a warehouse named on an invoice cannot be deleted', function () {
    ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(1, ['warehouse_id' => $this->secondWarehouse->id])])->assertCreated();

    $this->actingAs(($this->makeUser)('owner', null))->deleteJson("/api/v1/warehouses/{$this->secondWarehouse->id}")
        ->assertStatus(422)->assertJsonPath('code', 'WAREHOUSE_IN_USE');
});

test('the backfill gives an old order its single product', function () {
    ($this->lot)($this->glue, 10, 10);
    $done = ($this->build)([($this->output)($this->mattress, 3)], [($this->line)(1)]);
    DB::table('assembly_order_outputs')->delete();
    DB::table('assembly_orders')->update(['materials_actual_cost' => null, 'variance_amount' => null]);

    (require database_path('migrations/2026_12_07_100100_backfill_assembly_order_outputs.php'))->up();

    $row = DB::table('assembly_order_outputs')->where('assembly_order_id', $done['id'])->sole();

    expect($row->stock_lot_id)->toBe($done['finished_stock_lot_id'])
        ->and($row->remainder_stock_lot_id)->not->toBeNull()
        ->and((float) $row->total_cost)->toBe(10.0)
        ->and((float) DB::table('assembly_orders')->value('materials_actual_cost'))->toBe(10.0);
});

test('the grant migration mirrors furniture roles and gives other roles their defaults', function () {
    $assembler = Role::firstOrCreate(['slug' => 'assembler'], ['name' => 'assembler']);
    $operator = Role::firstOrCreate(['slug' => 'foam-operator'], ['name' => 'foam-operator']);
    $new = Permission::where('module', 'manufacturing_invoices')->pluck('id');
    $assembler->permissions()->detach($new);
    $operator->permissions()->detach($new);
    $assembler->permissions()->detach(Permission::where('slug', 'edit-furniture')->value('id'));

    (require database_path('migrations/2026_12_07_100200_grant_manufacturing_invoice_permissions.php'))->up();

    $held = fn (Role $role) => $role->permissions()->where('module', 'manufacturing_invoices')->pluck('slug')->sort()->values()->all();

    expect($held($assembler))->toBe(['view-manufacturing-invoices'])
        ->and($held($operator))->toBe(['edit-manufacturing-invoices', 'view-manufacturing-invoices']);
});

test('only roles with the invoice permissions can open one', function () {
    ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(1)], ($this->makeUser)('foam-operator', $this->unit->id))
        ->assertForbidden();
    ($this->create)([($this->output)($this->mattress, 1)], [($this->line)(1)], ($this->makeUser)('pos-cashier', $this->unit->id))
        ->assertForbidden();
});

test('the sale cost breakdown follows the product that was sold', function () {
    ($this->lot)($this->glue, 10, 10);
    $done = ($this->build)(
        [($this->output)($this->mattress, 1, ['cost_percent' => 80]), ($this->output)($this->pillow, 4, ['cost_percent' => 20])],
        [($this->line)(10, ['unit_price' => 20])],
    );

    $method = new ReflectionMethod(SaleCostBreakdownService::class, 'assemblyComponentsPerUnit');
    $parts = $method->invoke(
        app(SaleCostBreakdownService::class),
        AssemblyOrder::withoutGlobalScopes()->findOrFail($done['id']),
        $this->pillow->id,
    );

    // 200 on the invoice, 20% of it over 4 pillows.
    expect(array_sum(array_column($parts, 'per_unit')))->toBe(10.0);
});
