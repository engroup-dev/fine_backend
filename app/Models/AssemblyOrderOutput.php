<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\Auditable;
use App\Support\LotSize;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product of an assembly order (manufacturing invoice). Reached through its
 * order, which carries the unit scope.
 */
final class AssemblyOrderOutput extends Model
{
    use Auditable, HasUuids;

    protected $fillable = [
        'assembly_order_id',
        'inventory_item_id',
        'warehouse_id',
        'quantity',
        'length_m',
        'width_m',
        'height_m',
        'cost_percent',
        'total_cost',
        'unit_cost',
        'stock_lot_id',
        'remainder_stock_lot_id',
        'position',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'length_m' => 'decimal:3',
        'width_m' => 'decimal:3',
        'height_m' => 'decimal:3',
        'cost_percent' => 'decimal:4',
        'total_cost' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'position' => 'integer',
    ];

    /**
     * @return array{0: float, 1: float, 2: float}|null
     */
    public function size(): ?array
    {
        return LotSize::of($this->length_m, $this->width_m, $this->height_m);
    }

    public function assemblyOrder(): BelongsTo
    {
        return $this->belongsTo(AssemblyOrder::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class)->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withoutGlobalScopes();
    }
}
