<?php

declare(strict_types=1);

use App\Models\Role;
use App\Support\RolePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The manufacturing-invoice permissions on existing databases. Only these
 * three are granted, so permissions an admin removed stay removed: a role that
 * works with furniture mirrors what it holds there today, the others get their
 * configured defaults.
 */
return new class extends Migration
{
    private const MIRRORS = [
        'view-manufacturing-invoices' => 'view-furniture',
        'create-manufacturing-invoices' => 'create-furniture',
        'edit-manufacturing-invoices' => 'edit-furniture',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || Role::query()->doesntExist()) {
            return;
        }

        $catalog = RolePermissions::ensureCatalog();
        $defaults = config('permissions.role_permissions', []);

        Role::query()->with('permissions')->get()->each(function (Role $role) use ($catalog, $defaults): void {
            $held = $role->permissions->pluck('slug')->all();
            $configured = $defaults[$role->slug] ?? $defaults[str_replace('_', '-', (string) $role->slug)] ?? [];

            if ($configured === ['*']) {
                $slugs = array_keys(self::MIRRORS);
            } elseif (array_intersect($held, self::MIRRORS) !== []) {
                $slugs = array_keys(array_intersect(self::MIRRORS, $held));
            } else {
                $slugs = array_values(array_intersect(array_keys(self::MIRRORS), $configured));
            }

            $role->permissions()->syncWithoutDetaching(array_map(fn (string $slug) => $catalog[$slug]->id, $slugs));
        });
    }

    public function down(): void
    {
        // Granted permissions are left in place; removing them could lock users out.
    }
};
