<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WarehouseTransferLine extends Model
{
    use Auditable, HasFactory, HasUuids;

    protected $fillable = [
        'warehouse_transfer_id',
        'inventory_item_id',
        'quantity',
        'uom',
        'uom_quantity',
    ];

    /**
     * `quantity` is always in the item's stock unit and is what moves;
     * `uom` / `uom_quantity` record the unit and amount the line was entered in.
     */
    protected $casts = [
        'quantity' => 'decimal:4',
        'uom_quantity' => 'decimal:4',
    ];

    public function warehouseTransfer(): BelongsTo
    {
        return $this->belongsTo(WarehouseTransfer::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
