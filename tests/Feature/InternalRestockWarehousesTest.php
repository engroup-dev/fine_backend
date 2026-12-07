<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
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
 * User note (Dec 2026): stock has to move from the main raw-materials store to
 * the production department's raw-materials store — a sub-warehouse of another
 * unit. An internal restock may now name both stores.
 */
beforeEach(function (): void {
    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Unit', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $makeUnit = fn (string $name, string $code) => OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => $name, 'code' => $code, 'unit_type' => 'manufactory', 'currency' => 'LYD', 'status' => 'active',
    ]);
    $this->procurement = $makeUnit('Procurement', 'PROC-01');
    $this->foam = $makeUnit('Foam', 'FOAM-01');
    seedUnitAccounts([$this->procurement, $this->foam]);

    $this->procMain = Warehouse::create(['operating_unit_id' => $this->procurement->id, 'name' => 'Proc yard']);
    $this->procRaw = Warehouse::create(['operating_unit_id' => $this->procurement->id, 'name' => 'Main raw store', 'parent_id' => $this->procMain->id]);
    $this->foamMain = Warehouse::create(['operating_unit_id' => $this->foam->id, 'name' => 'Foam yard']);
    $this->foamRaw = Warehouse::create(['operating_unit_id' => $this->foam->id, 'name' => 'Production raw store', 'parent_id' => $this->foamMain->id]);

    $user = User::factory()->create(['must_change_password' => false]);
    $role = Role::firstOrCreate(['slug' => 'owner'], ['name' => 'Owner']);
    UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'operating_unit_id' => null]);
    $this->asFoam = fn () => $this->actingAs($user)->withHeaders(['X-Operating-Unit-ID' => $this->foam->id]);

    $this->polyol = InventoryItem::create(['name' => 'Polyol', 'code' => 'POL-1', 'item_type' => 'raw_material', 'unit_of_measure' => 'liter']);
    $this->lot = fn (Warehouse $warehouse, float $quantity, float $cost) => StockLot::create([
        'inventory_item_id' => $this->polyol->id, 'warehouse_id' => $warehouse->id,
        'lot_number' => 'L-'.uniqid(), 'quantity' => $quantity, 'unit_cost' => $cost, 'status' => 'available',
    ]);

    $this->request = fn (array $extra = []) => ($this->asFoam)()->postJson('/api/v1/internal-restock-requests', [
        'request_number' => 'RST-'.uniqid(),
        'source_unit_id' => $this->procurement->id,
        'lines' => [['inventory_item_id' => $this->polyol->id, 'quantity' => 30]],
        ...$extra,
    ]);

    $this->fulfil = function (string $id): void {
        ($this->asFoam)()->putJson("/api/v1/internal-restock-requests/{$id}/approve")->assertOk();
        ($this->asFoam)()->postJson("/api/v1/internal-restock-requests/{$id}/fulfill")->assertOk();
    };
});

test('a restock draws from the named source store and lands in the named sub-warehouse', function () {
    // Older stock elsewhere in the source unit must not be drawn.
    ($this->lot)($this->procMain, 100, 2);
    ($this->lot)($this->procRaw, 50, 3);

    $id = ($this->request)([
        'source_warehouse_id' => $this->procRaw->id,
        'destination_warehouse_id' => $this->foamRaw->id,
    ])->assertCreated()
        ->assertJsonPath('destination_warehouse.name', 'Production raw store')
        ->json('id');

    ($this->fulfil)($id);

    $landed = StockLot::withoutGlobalScopes()->where('warehouse_id', $this->foamRaw->id)->sole();
    expect((float) $landed->quantity)->toBe(30.0)
        ->and((float) $landed->unit_cost)->toBe(3.0);

    expect((float) StockLot::withoutGlobalScopes()->where('warehouse_id', $this->procRaw->id)->sum('quantity'))->toBe(20.0)
        ->and((float) StockLot::withoutGlobalScopes()->where('warehouse_id', $this->procMain->id)->sum('quantity'))->toBe(100.0);

    expect(InventoryMovement::withoutGlobalScopes()->where('reference_id', $id)->count())->toBe(2);
});

test('without named stores a restock behaves as before', function () {
    ($this->lot)($this->procMain, 100, 2);

    $id = ($this->request)()->assertCreated()->json('id');
    ($this->fulfil)($id);

    expect((float) StockLot::withoutGlobalScopes()->where('warehouse_id', $this->foamMain->id)->sum('quantity'))->toBe(30.0);
});

test('a named store must belong to its side of the restock', function () {
    ($this->request)(['destination_warehouse_id' => $this->procRaw->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'RESTOCK_WAREHOUSE_UNIT_MISMATCH');

    ($this->request)(['source_warehouse_id' => $this->foamRaw->id])
        ->assertStatus(422)
        ->assertJsonPath('code', 'RESTOCK_WAREHOUSE_UNIT_MISMATCH');
});

test('a source store short of stock refuses the restock even when the unit has enough elsewhere', function () {
    ($this->lot)($this->procMain, 100, 2);
    ($this->lot)($this->procRaw, 10, 3);

    $id = ($this->request)(['source_warehouse_id' => $this->procRaw->id])->assertCreated()->json('id');

    ($this->asFoam)()->putJson("/api/v1/internal-restock-requests/{$id}/approve")->assertOk();
    ($this->asFoam)()->postJson("/api/v1/internal-restock-requests/{$id}/fulfill")->assertStatus(422);

    expect((float) StockLot::withoutGlobalScopes()->where('warehouse_id', $this->procRaw->id)->sum('quantity'))->toBe(10.0);
});

test('a requester can list the other unit\'s stores to pick from', function () {
    $rows = collect(($this->asFoam)()
        ->getJson("/api/v1/internal-restock-requests/unit-warehouses/{$this->procurement->id}")
        ->assertOk()
        ->json('data'));

    expect($rows->pluck('path')->sort()->values()->all())->toBe(['Proc yard', 'Proc yard / Main raw store']);
});
