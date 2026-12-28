<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\OperatingUnit;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\ChartOfAccountsTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// User note (Dec 26, 2026): the payroll sheet had no way to edit it.
beforeEach(function (): void {
    $company = Company::create(['name' => 'Fine Foam Mfg', 'default_currency' => 'LYD']);
    $this->seed(ChartOfAccountsTestSeeder::class);
    $blueprint = UnitBlueprint::create(['name' => 'Furniture', 'workflow_set' => [], 'default_role_template' => [], 'default_inventory_config' => []]);
    $this->unit = OperatingUnit::create([
        'company_id' => $company->id, 'blueprint_id' => $blueprint->id,
        'name' => 'Furniture Plant', 'code' => 'FURN-01', 'unit_type' => 'manufactory', 'status' => 'active',
    ]);
    $this->treasury = linkedTreasury($this->unit);

    $user = function (string $slug): User {
        $user = User::factory()->create(['must_change_password' => false]);
        $role = Role::create(['name' => $slug, 'slug' => $slug]);
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'operating_unit_id' => null]);

        return $user;
    };
    $this->owner = $user('owner');
    $this->hr = $user('hr-manager');

    foreach ([3000, 2000] as $i => $salary) {
        Employee::create([
            'entity_id' => Entity::create(['name' => "Worker {$i}", 'entity_type' => 'individual'])->id,
            'operating_unit_id' => $this->unit->id, 'job_title' => 'Worker', 'pay_type' => 'monthly',
            'monthly_salary' => $salary, 'hire_date' => '2026-01-01', 'status' => 'active',
        ]);
    }

    $this->actingAs($this->owner);
    $id = $this->postJson('/api/v1/payroll-runs', ['period' => '2026-08'])->assertCreated()->json('id');
    $this->run = $this->postJson("/api/v1/payroll-runs/{$id}/calculate")->assertOk()->json();
    $this->slip = collect($this->run['payslips'])->first(fn (array $p): bool => (float) $p['base_pay'] === 3000.0);

    $this->edit = fn (array $changes = []) => $this->putJson("/api/v1/payslips/{$this->slip['id']}", [
        'base_pay' => 3000, 'attendance_pay' => 0, 'overtime_pay' => 0, 'additions' => [], 'deductions' => [], ...$changes,
    ]);
    $this->act = fn (string $action, array $body = []) => $this->postJson("/api/v1/payroll-runs/{$this->run['id']}/{$action}", $body);
});

test('editing a payslip works out gross, net and the run totals, and keeps the calculated figures', function (): void {
    ($this->edit)([
        'base_pay' => 2800, 'overtime_pay' => 150, 'reason' => 'تصحيح أيام الغياب',
        'additions' => [['type' => 'BONUS', 'amount' => 100]],
        'deductions' => [['type' => 'OTHER', 'amount' => 50]],
    ])->assertOk();

    // A second edit replaces the manual lines and still remembers payroll's own figure.
    $slip = ($this->edit)([
        'base_pay' => 2900, 'overtime_pay' => 150, 'reason' => 'تصحيح',
        'additions' => [['type' => 'BONUS', 'amount' => 200]],
        'deductions' => [['type' => 'OTHER', 'amount' => 50]],
    ])->assertOk()->json();

    expect((float) $slip['gross_pay'])->toBe(3250.0)
        ->and((float) $slip['net_pay'])->toBe(3200.0)
        ->and($slip['additions'])->toHaveCount(1)
        ->and((float) $slip['manual_edit']['calculated']['base_pay'])->toBe(3000.0)
        ->and($slip['manual_edit']['edited_by_user_id'])->toBe($this->owner->id);

    $run = PayrollRun::findOrFail($this->run['id']);
    expect((float) $run->total_gross)->toBe(5250.0)
        ->and((float) $run->total_deductions)->toBe(50.0)
        ->and((float) $run->total_net)->toBe(5200.0);
});

test('an edited run posts a balanced entry on the edited figures', function (): void {
    ($this->edit)(['base_pay' => 2800, 'reason' => 'تصحيح', 'additions' => [['type' => 'BONUS', 'amount' => 100]], 'deductions' => [['type' => 'OTHER', 'amount' => 50]]])->assertOk();

    foreach (['submit', 'approve', 'mark-paid'] as $action) {
        ($this->act)($action)->assertOk();
    }
    ($this->act)('post', ['cash_account_id' => $this->treasury->id])->assertOk();

    $accrual = JournalEntry::where('description', 'Payroll 2026-08 accrued')->with('lines')->sole();
    expect((float) $accrual->lines->sum('debit'))->toBe(4900.0)
        ->and((float) $accrual->lines->sum('credit'))->toBe(4900.0);

    // On the ledger now: no more edits.
    ($this->act)('reopen')->assertStatus(422)->assertJson(['code' => 'INVALID_STATE_TRANSITION']);
    ($this->edit)()->assertStatus(422);
});

test('changing calculated pay needs a reason, and deductions cannot exceed gross', function (): void {
    ($this->edit)(['base_pay' => 2500])->assertStatus(422)->assertJson(['code' => 'PAYSLIP_EDIT_REASON_REQUIRED']);
    ($this->edit)(['base_pay' => 100, 'reason' => 'x', 'deductions' => [['type' => 'OTHER', 'amount' => 500]]])->assertStatus(422);

    // Refused edits leave nothing behind.
    expect((float) PayrollRun::findOrFail($this->run['id'])->payslips()->find($this->slip['id'])->base_pay)->toBe(3000.0);

    // Only one-off lines changed: no reason needed.
    ($this->edit)(['deductions' => [['type' => 'OTHER', 'amount' => 25]]])->assertOk();
});

test('a run is sent back to review for editing before it is posted', function (string ...$steps): void {
    foreach ($steps as $action) {
        ($this->act)($action)->assertOk();
    }
    ($this->edit)()->assertStatus(422);

    ($this->act)('reopen')->assertOk()->assertJson(['status' => 'calculated', 'approved_by_user_id' => null]);
    ($this->edit)(['base_pay' => 2900, 'reason' => 'تصحيح'])->assertOk();

    // The whole cycle runs again and reaches the ledger once, on the edited pay.
    foreach (['submit', 'approve', 'mark-paid'] as $action) {
        ($this->act)($action)->assertOk();
    }
    ($this->act)('post', ['cash_account_id' => $this->treasury->id])->assertOk();

    expect((float) JournalEntry::where('description', 'Payroll 2026-08 accrued')->sole()->lines()->sum('debit'))->toBe(4900.0);
})->with([
    'submitted' => ['submit'],
    'approved' => ['submit', 'approve'],
    'paid' => ['submit', 'approve', 'mark-paid'],
]);

test('HR may pull back its submission but not an accounting approval', function (): void {
    $this->actingAs($this->hr);
    ($this->act)('submit')->assertOk();
    ($this->act)('reopen')->assertOk();
    ($this->act)('submit')->assertOk();

    $this->actingAs($this->owner);
    ($this->act)('approve')->assertOk();

    $this->actingAs($this->hr);
    ($this->act)('reopen')->assertStatus(403);
});
