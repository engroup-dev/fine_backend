<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssemblyOrderStatus;
use App\Models\Traits\Auditable;
use App\Models\Traits\BelongsToOperatingUnit;
use App\Models\Traits\HasOptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * W4-07 (decision #12): an assembly order (ASM-), shown to users as a
 * manufacturing invoice. Written only by AssemblyOrderService.
 */
final class AssemblyOrder extends Model
{
    use Auditable, BelongsToOperatingUnit, HasOptimisticLocking, HasUuids, SoftDeletes;

    protected $fillable = [
        'operating_unit_id',
        'number',
        'finished_item_id',
        'quantity',
        'output_warehouse_id',
        'status',
        'bundle_id',
        'notes',
        'total_cost',
        'labor_cost',
        'materials_actual_cost',
        'variance_amount',
        'finished_stock_lot_id',
        'journal_entry_id',
        'created_by_user_id',
        'completed_by_user_id',
        'completed_at',
        'cancelled_at',
        'record_version',
    ];

    protected $casts = [
        'status' => AssemblyOrderStatus::class,
        'quantity' => 'decimal:4',
        'total_cost' => 'decimal:4',
        'labor_cost' => 'decimal:4',
        'materials_actual_cost' => 'decimal:4',
        'variance_amount' => 'decimal:4',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'record_version' => 'integer',
    ];

    public function laborLogs(): HasMany
    {
        return $this->hasMany(AssemblyOrderLaborLog::class)->orderBy('work_date')->orderBy('created_at');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AssemblyOrderLine::class)->orderBy('position')->orderBy('created_at');
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(AssemblyOrderOutput::class)->orderBy('position');
    }

    public function finishedItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'finished_item_id')->withTrashed();
    }

    public function outputWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'output_warehouse_id')->withoutGlobalScopes();
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class)->withTrashed();
    }

    /**
     * The finished-goods lot produced on completion, whatever the caller's unit scope.
     */
    public function finishedStockLot(): BelongsTo
    {
        return $this->belongsTo(StockLot::class, 'finished_stock_lot_id')->withoutGlobalScopes();
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function operatingUnit(): BelongsTo
    {
        return $this->belongsTo(OperatingUnit::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }
}
