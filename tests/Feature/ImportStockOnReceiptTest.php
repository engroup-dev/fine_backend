<?php

declare(strict_types=1);

use App\Enums\PaymentRoute;
use App\Enums\PurchaseOrderStatus;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\InternalRestockRequest;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\ItemCategory;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OperatingUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockLot;
use App\Models\Supplier;
use App\Models\UnitBlueprint;
use App\Models\Warehouse;
use App\Services\PurchaseOrderStateService;
use App\Services\SalesOrderService;
use App\Services\StockIssueService;
use App\Services\StockLotService;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * User note (Dec 2026): imported goods did not show in the warehouse until the
 * order was closed. A paid foreign order now stocks its goods at receipt, at
 * the booked supplier cost; close adds the landed costs to the stock still on
 * hand and sends the share of stock already used to cost of sales.
 */
beforeEach(function () {
    $this->company = Company::create(['name' => 'Fine', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);

    $blueprint = UnitBlueprint::create([
        'name' => 'Blueprint', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => [],
    ]);
    $makeUnit = fn (string $name, string $code) => OperatingUnit::create([
        'company_id' => $this->company->id, 'blueprint_id' => $blueprint->id,
        'name' => $name, 'code' => $code, 'unit_type' => 'warehouse',
    ]);
    $this->unit = $makeUnit('Procurement', 'PROC-01');
    $this->foam = $makeUnit('Foam', 'FOAM-01');
    seedUnitAccounts([$this->unit, $this->foam]);

    $this->warehouse = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Port depot']);
    $this->subStore = Warehouse::create(['operating_unit_id' => $this->unit->id, 'name' => 'Raw store', 'parent_id' => $this->warehouse->id]);
    Warehouse::create(['operating_unit_id' => $this->foam->id, 'name' => 'Foam yard']);

    $this->supplier = Supplier::create(['operating_unit_id' => $this->unit->id, 'name' => 'Chem Co', 'default_currency' => 'USD']);
    $category = ItemCategory::create(['name' => 'Raw', 'code' => 'RAW', 'item_type' => 'raw_material']);
    $this->polyol = InventoryItem::create([
        'name' => 'Polyol', 'code' => 'POL-1', 'item_type' => 'raw_material', 'unit_of_measure' => 'liter', 'category_id' => $category->id,
    ]);

    $this->state = app(PurchaseOrderStateService::class);

    // 100 L at 10 USD, booked and paid at 5.0 → 5,000 LYD, 50 LYD/L before landed costs.
    $this->receivedOrder = function (bool $legacyReceipt = false): PurchaseOrder {
        $order = PurchaseOrder::create([
            'operating_unit_id' => $this->unit->id, 'supplier_id' => $this->supplier->id,
            'currency' => 'USD', 'negotiated_price' => 10, 'quantity' => 100,
            'booked_fx_rate' => 5.0, 'status' => PurchaseOrderStatus::Draft,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $order->id, 'inventory_item_id' => $this->polyol->id,
            'quantity' => 100, 'unit_price' => 10, 'currency' => 'USD',
        ]);

        $this->state->transitionToPendingPayment($order);
        $this->state->selectPaymentRoute($order->fresh(), PaymentRoute::Market, 1000);
        $this->state->executePayment($order->paymentRequests()->first(), 5.0, paymentSourceAccountId: cashLeafId());
        $this->state->confirmShipment($order->fresh());
        $this->state->arriveAtPort($order->fresh());
        $this->state->transportToWarehouse($order->fresh());
        $this->state->arriveAtWarehouse($order->fresh(), $this->warehouse->id);
        if ($legacyReceipt) {
            // A receipt recorded before goods were stocked at receipt.
            GoodsReceipt::create(['purchase_order_id' => $order->id, 'warehouse_id' => $this->warehouse->id, 'received_qty' => 100]);
            $order->update(['status' => PurchaseOrderStatus::Received]);
        } else {
            $this->state->receiveGoods($order->fresh(), $this->warehouse->id, 100);
        }

        return $order->fresh();
    };

    $this->balance = fn (string $code, ?string $unitId = null) => round((float) JournalLine::query()
        ->whereHas('account', fn ($q) => $q->where('account_code', $code))
        ->when($unitId !== null, fn ($q) => $q->where('operating_unit_id', $unitId))
        ->sum(DB::raw('debit - credit')), 4);
});

test('received goods are in the warehouse at once, valued at the booked supplier cost', function () {
    $order = ($this->receivedOrder)();

    expect($order->status)->toBe(PurchaseOrderStatus::Received)
        ->and(GoodsReceipt::where('purchase_order_id', $order->id)->sole()->stocked_at_receipt)->toBeTrue();

    $lot = StockLot::withoutGlobalScopes()->where('warehouse_id', $this->warehouse->id)->sole();
    expect((float) $lot->quantity)->toBe(100.0)
        ->and((float) $lot->unit_cost)->toBe(50.0);

    // Inventory in, the supplier advance cleared — at receipt, not at close.
    expect(($this->balance)('111'))->toBe(5000.0)
        ->and(($this->balance)('15'))->toBe(0.0);
});

test('close spreads landed costs over stock still on hand and sends the used share to cost of sales', function () {
    $order = ($this->receivedOrder)();
    $order->landedCostLines()->create(['type' => 'freight', 'amount' => 800, 'currency' => 'LYD', 'is_confirmed' => true]);
    $order->landedCostLines()->create(['type' => 'customs', 'amount' => 200, 'currency' => 'LYD', 'is_confirmed' => true]);

    // Before close: 30 L moved to a sub-store, 20 L restocked to the foam
    // unit, 10 L consumed. 70 L remain held somewhere; 10 L are gone.
    app(StockLotService::class)->transferBetweenWarehouses($this->polyol->id, $this->warehouse->id, $this->subStore->id, 30);
    $restock = InternalRestockRequest::create([
        'request_number' => 'RST-1', 'requesting_unit_id' => $this->foam->id,
        'source_unit_id' => $this->unit->id, 'source_warehouse_id' => $this->warehouse->id, 'status' => 'approved',
    ]);
    $restock->lines()->create(['inventory_item_id' => $this->polyol->id, 'quantity' => 20]);
    app(SalesOrderService::class)->fulfillRestock($restock);
    app(StockIssueService::class)->drawFromUnit($this->polyol->id, 10, $this->unit->id, 'Test', (string) $order->id, 'consumption', $this->warehouse->id);

    $this->state->completeOrder($order->fresh());

    // 1,000 landed over 100 L = 10 L more per litre.
    $lots = StockLot::withoutGlobalScopes()->where('quantity', '>', 0)->get();
    expect($lots->pluck('unit_cost')->map(fn ($c) => (float) $c)->unique()->values()->all())->toBe([60.0])
        ->and((float) $lots->sum('quantity'))->toBe(90.0);

    $close = JournalEntry::where('source_document_type', 'PurchaseOrder')->where('source_document_id', $order->id)
        ->where('description', 'like', '%landed costs')->sole();
    $line = fn (string $code, ?string $unitId = null) => $close->lines()->whereHas('account', fn ($q) => $q->where('account_code', $code))
        ->when($unitId !== null, fn ($q) => $q->where('operating_unit_id', $unitId))->sum('debit');

    // 70 L in procurement (40 depot + 30 sub-store) and 20 L in foam carry the uplift; 10 L used → 51.
    expect((float) $line('111', $this->unit->id))->toBe(700.0)
        ->and((float) $line('111', $this->foam->id))->toBe(200.0)
        ->and((float) $line('51'))->toBe(100.0)
        ->and((float) $close->lines()->whereHas('account', fn ($q) => $q->where('account_code', '23'))->sum('credit'))->toBe(1000.0)
        ->and($close->isBalanced())->toBeTrue();

    expect(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'revaluation')->where('reference_id', $order->id)->count())->toBe(3);

    // The goods were posted once: inventory never counts them twice.
    expect(JournalEntry::where('source_document_type', 'PurchaseOrder')->where('source_document_id', $order->id)->count())->toBe(2)
        ->and(($this->balance)('15'))->toBe(0.0);
    expect($order->fresh()->status)->toBe(PurchaseOrderStatus::Complete);
});

test('close with no landed costs posts nothing more', function () {
    $order = ($this->receivedOrder)();

    $this->state->completeOrder($order->fresh());

    expect(JournalEntry::where('source_document_type', 'PurchaseOrder')->where('source_document_id', $order->id)->count())->toBe(1)
        ->and((float) StockLot::withoutGlobalScopes()->sole()->unit_cost)->toBe(50.0);
});

test('an order received before the change still stocks and posts everything at close', function () {
    $order = ($this->receivedOrder)(legacyReceipt: true);

    expect(StockLot::withoutGlobalScopes()->count())->toBe(0);

    $order->landedCostLines()->create(['type' => 'freight', 'amount' => 1000, 'currency' => 'LYD', 'is_confirmed' => true]);
    $this->state->completeOrder($order->fresh());

    $lot = StockLot::withoutGlobalScopes()->sole();
    expect((float) $lot->unit_cost)->toBe(60.0)
        ->and(($this->balance)('111'))->toBe(6000.0)
        ->and(($this->balance)('15'))->toBe(0.0);
});
