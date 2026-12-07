<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hours of one role spent on one furniture assembly order, at the role's
 * rate on the work date (HR-05: the rate is a snapshot and never moves).
 */
final class AssemblyOrderLaborLog extends Model
{
    use HasUuids;

    protected $fillable = [
        'assembly_order_id',
        'employee_id',
        'role',
        'work_date',
        'hours',
        'hourly_rate',
        'amount',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'work_date' => 'date',
        'hours' => 'decimal:4',
        'hourly_rate' => 'decimal:4',
        'amount' => 'decimal:4',
    ];

    public function assemblyOrder(): BelongsTo
    {
        return $this->belongsTo(AssemblyOrder::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
