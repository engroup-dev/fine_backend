<?php

declare(strict_types=1);

use App\Enums\PurchaseOrderStatus;
use App\Exceptions\InvalidStateTransitionException;
use App\Models\Account;
use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\Supplier;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Warehouse;
use App\Services\CoaLinkService;
use App\Services\PurchaseOrderStateService;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::create(['name' => 'Fine Deferred PO Test', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $this->blueprint = UnitBlueprint::create([
        'name' => 'BP', 'workflow_set' => '[]', 'default_role_template' => '[]', 'default_inventory_config' => '[]',
    ]);
    $this->unit = OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $this->blueprint->id,
        'name' => 'Test Unit', 'code' => 'DPO-1', 'unit_type' => 'manufactory', 'status' => 'active',
    ]);
    $this->warehouse = Warehouse::create([
        'operating_unit_id' => $this->unit->id, 'name' => 'WH', 'code' => 'WH-1',
    ]);
    $this->supplier = Supplier::create([
        'operating_unit_id' => $this->unit->id, 'name' => 'Local Vendor', 'default_currency' => 'LYD',
    ]);

    seedUnitAccounts($this->unit);

    // Create a procurement-eligible inventory category + items so the
    // purchase_order_items FK to inventory_items is satisfied.
    $this->category = ItemCategory::create([
        'name' => 'Raw Materials', 'code' => 'RM', 'parent_id' => null,
        'item_type' => 'raw_material',
    ]);
    $this->itemA = InventoryItem::create([
        'name' => 'Steel Rod', 'code' => 'SR-1', 'item_type' => 'raw_material',
        'unit_of_measure' => 'piece', 'category_id' => $this->category->id,
    ]);
    $this->itemB = InventoryItem::create([
        'name' => 'Wooden Plank', 'code' => 'WP-1', 'item_type' => 'raw_material',
        'unit_of_measure' => 'piece', 'category_id' => $this->category->id,
    ]);

    $this->globalRole = Role::create(['name' => 'AM', 'slug' => 'accounting-manager']);
    $this->globalUser = User::factory()->create(['must_change_password' => false]);
    UserRole::create([
        'user_id' => $this->globalUser->id,
        'role_id' => $this->globalRole->id,
        'operating_unit_id' => null,
    ]);

    $this->stateService = app(PurchaseOrderStateService::class);
});

function deferredOrder(array $quantities): array
{
    /** @var TestCase $test */
    $test = test();

    $order = PurchaseOrder::create([
        'operating_unit_id' => $test->unit->id,
        'supplier_id' => $test->supplier->id,
        'currency' => 'LYD',
        'kind' => 'local',
        'payment_type' => 'deferred',
        'status' => 'approved',
        'negotiated_price' => 0,
        'quantity' => array_sum($quantities),
        'destination_warehouse_id' => $test->warehouse->id,
    ]);

    $items = [];
    foreach (array_values($quantities) as $i => $qty) {
        $items[] = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'inventory_item_id' => $i === 0 ? $test->itemA->id : $test->itemB->id,
            'quantity' => $qty, 'unit_price' => 50, 'currency' => 'LYD', 'received_quantity' => 0,
        ]);
    }

    return [$order, $items];
}

function orderLots(PurchaseOrder $order)
{
    return StockLot::withoutGlobalScopes()->where('lot_number', 'like', 'PO-'.substr((string) $order->id, 0, 8).'%');
}

function supplierBalance(): float
{
    /** @var TestCase $test */
    $test = test();
    $account = Account::find($test->supplier->fresh()->account_id);

    return (float) $account->journalLines()->sum('credit') - (float) $account->journalLines()->sum('debit');
}

beforeEach(function () {
    $this->supplier->update([
        'account_id' => app(CoaLinkService::class)->provisionNextSubAccount('221', 'مورد محلي', $this->company->id),
    ]);
    $this->api = fn () => $this->actingAs($this->globalUser)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);
});

test('a deferred order needs a supplier with an account and a receiving warehouse', function () {
    $payload = [
        'operating_unit_id' => $this->unit->id,
        'kind' => 'local',
        'payment_type' => 'deferred',
        'items' => [['inventory_item_id' => $this->itemA->id, 'quantity' => 4, 'unit_price' => 50]],
    ];

    $noAccount = Supplier::create(['operating_unit_id' => $this->unit->id, 'name' => 'No account', 'default_currency' => 'LYD']);
    ($this->api)()->postJson('/api/v1/purchase-orders', $payload + ['supplier_id' => $noAccount->id, 'destination_warehouse_id' => $this->warehouse->id])
        ->assertStatus(422)->assertJsonPath('code', 'DEFERRED_SUPPLIER_NO_ACCOUNT');

    ($this->api)()->postJson('/api/v1/purchase-orders', $payload + ['supplier_id' => $this->supplier->id])
        ->assertStatus(422)->assertJsonPath('code', 'DEFERRED_WAREHOUSE_REQUIRED');

    ($this->api)()->postJson('/api/v1/purchase-orders', $payload + ['supplier_id' => $this->supplier->id, 'destination_warehouse_id' => $this->warehouse->id])
        ->assertCreated()->assertJsonPath('data.payment_type', 'deferred');

    // Foreign orders and plain local ones stay cash.
    ($this->api)()->postJson('/api/v1/purchase-orders', [
        'operating_unit_id' => $this->unit->id, 'supplier_id' => $this->supplier->id,
        'kind' => 'local', 'negotiated_price' => 100, 'quantity' => 1,
    ])->assertCreated()->assertJsonPath('data.payment_type', 'cash');
});

test('each receipt of a deferred order stocks only what it brought in and owes it to the supplier', function () {
    [$order, [$a, $b]] = deferredOrder([10, 4]);

    // First receipt: 6 of A, none of B.
    ($this->api)()->postJson("/api/v1/purchase-orders/{$order->id}/receive", ['items' => [
        ['id' => $a->id, 'received_quantity' => 6],
        ['id' => $b->id, 'received_quantity' => 0],
    ]])->assertOk();

    expect($order->fresh()->status)->toBe(PurchaseOrderStatus::Approved)
        ->and((float) orderLots($order)->sum('quantity'))->toBe(6.0)
        ->and(supplierBalance())->toBe(300.0);

    // Second receipt: the rest. Only the new 4 of A and 4 of B are stocked.
    ($this->api)()->postJson("/api/v1/purchase-orders/{$order->id}/receive", ['items' => [
        ['id' => $a->id, 'received_quantity' => 10],
        ['id' => $b->id, 'received_quantity' => 4],
    ]])->assertOk();

    $lots = orderLots($order)->get();
    expect($order->fresh()->status)->toBe(PurchaseOrderStatus::Closed)
        ->and($lots)->toHaveCount(3)
        ->and($lots->pluck('lot_number')->unique())->toHaveCount(3)
        ->and((float) $lots->where('inventory_item_id', $this->itemA->id)->sum('quantity'))->toBe(10.0)
        ->and((float) $lots->where('inventory_item_id', $this->itemB->id)->sum('quantity'))->toBe(4.0)
        ->and(supplierBalance())->toBe(700.0);

    // Inventory carries the same 700 (raw materials → 111), and every entry balances.
    $inventory = Account::where('account_code', '111')->first();
    $entries = JournalEntry::where('source_document_type', 'PurchaseOrder')->where('source_document_id', $order->id)->with('lines')->get();
    expect($entries)->toHaveCount(2)
        ->and((float) $entries->flatMap->lines->where('account_id', $inventory->id)->sum('debit'))->toBe(700.0);
    $entries->each(fn ($e) => expect(round($e->lines->sum('debit') - $e->lines->sum('credit'), 4))->toEqual(0));

    // Paid later by voucher, never on the order.
    expect(fn () => $this->stateService->payLocal($order->fresh(), Account::where('account_code', '121101')->value('id')))
        ->toThrow(InvalidStateTransitionException::class);
});

test('a cash local order still stocks nothing until it is paid', function () {
    $order = PurchaseOrder::create([
        'operating_unit_id' => $this->unit->id, 'supplier_id' => $this->supplier->id, 'currency' => 'LYD',
        'kind' => 'local', 'status' => 'approved', 'negotiated_price' => 0, 'quantity' => 2,
        'destination_warehouse_id' => $this->warehouse->id,
    ]);
    $item = PurchaseOrderItem::create([
        'purchase_order_id' => $order->id, 'inventory_item_id' => $this->itemA->id,
        'quantity' => 2, 'unit_price' => 50, 'currency' => 'LYD', 'received_quantity' => 0,
    ]);

    $this->stateService->receiveItems($order, [['id' => $item->id, 'received_quantity' => 2]]);

    expect($order->fresh()->status)->toBe(PurchaseOrderStatus::Received)
        ->and(orderLots($order)->count())->toBe(0)
        ->and(supplierBalance())->toBe(0.0);
});
