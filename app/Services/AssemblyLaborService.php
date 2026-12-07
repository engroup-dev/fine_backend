<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AssemblyOrderStatus;
use App\Exceptions\LedgerRuleException;
use App\Models\AssemblyOrder;
use App\Models\AssemblyOrderLaborLog;
use App\Models\Employee;
use App\Models\LaborRoleRate;
use App\Models\Scopes\OperatingUnitScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * FUR-06 / HR-05 (user note, Dec 2026): labour — sewing, upholstery,
 * carpentry — is part of what a furniture product costs. Hours are logged on
 * a draft assembly order at the role's rate in force on the work date, a
 * snapshot that never moves; completion adds the total to the finished lots.
 * Costing stays on actuals: no estimate, only hours someone logged.
 */
final class AssemblyLaborService
{
    /**
     * @param  array{role?: string|null, employee_id?: string|null, work_date: string, hours: float|int|string, notes?: string|null}  $data
     *
     * @throws LedgerRuleException
     */
    public function log(AssemblyOrder $order, array $data, User $user): AssemblyOrderLaborLog
    {
        return DB::transaction(function () use ($order, $data, $user): AssemblyOrderLaborLog {
            $locked = AssemblyOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);

            $employee = ($data['employee_id'] ?? null) !== null
                ? Employee::withoutGlobalScope(OperatingUnitScope::class)->find($data['employee_id'])
                : null;

            $role = trim((string) ($data['role'] ?? '')) ?: (string) ($employee?->labor_role ?? '');

            if ($role === '') {
                throw new LedgerRuleException('حدّد الدور (خياط، نجار…) أو موظفاً له دور عمل.', 'LABOR_ROLE_REQUIRED');
            }

            $workDate = (string) $data['work_date'];
            $rate = LaborRoleRate::query()
                ->where('role', $role)
                ->whereDate('effective_from', '<=', $workDate)
                ->orderByDesc('effective_from')
                ->value('hourly_rate');

            if ($rate === null) {
                throw new LedgerRuleException(
                    "لا يوجد أجر ساعة للدور «{$role}» نافذ في {$workDate} — أضفه من «أجور الأدوار» أولاً.",
                    'LABOR_RATE_MISSING',
                    ['role' => $role, 'work_date' => $workDate],
                );
            }

            $hours = round((float) $data['hours'], 4);

            return AssemblyOrderLaborLog::create([
                'assembly_order_id' => $locked->id,
                'employee_id' => $employee?->id,
                'role' => $role,
                'work_date' => $workDate,
                'hours' => $hours,
                'hourly_rate' => round((float) $rate, 4),
                'amount' => round($hours * (float) $rate, 4),
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $user->id,
            ]);
        });
    }

    /**
     * @throws LedgerRuleException
     */
    public function remove(AssemblyOrder $order, string $logId): void
    {
        DB::transaction(function () use ($order, $logId): void {
            $locked = AssemblyOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);

            AssemblyOrderLaborLog::query()
                ->where('assembly_order_id', $locked->id)
                ->whereKey($logId)
                ->firstOrFail()
                ->delete();
        });
    }

    public function totalFor(AssemblyOrder $order): float
    {
        return round((float) AssemblyOrderLaborLog::query()->where('assembly_order_id', $order->id)->sum('amount'), 4);
    }

    private function ensureDraft(AssemblyOrder $order): void
    {
        if ($order->status !== AssemblyOrderStatus::Draft) {
            throw new LedgerRuleException(
                "أمر التجميع {$order->number} لم يعد مسودة؛ تُسجَّل ساعات العمل قبل إتمامه فقط.",
                'ASSEMBLY_NOT_DRAFT',
                ['status' => $order->status->value],
            );
        }
    }
}
