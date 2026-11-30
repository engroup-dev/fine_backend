<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class ItemCategory extends Model
{
    use Auditable, HasFactory, HasUuids, SoftDeletes;

    protected static function booted(): void
    {
        // The full code is derived from the parent's code plus this category's
        // own segment — but only for categories that opt into the segment
        // system. Pre-existing flat categories (no code_segment, e.g. the
        // ones SystemBootstrapSeeder creates with a manual 'CAT-FOAM' code)
        // keep whatever `code` was set directly.
        self::saving(function (ItemCategory $category): void {
            if ($category->code_segment !== null) {
                $category->code = self::buildCode($category->parent_id, $category->code_segment);
            }
        });

        // Re-parenting or re-segmenting a category invalidates every
        // descendant's code, so cascade the recompute down the tree.
        self::saved(function (ItemCategory $category): void {
            if ($category->wasChanged('code')) {
                $category->children()->get()->each(fn (self $child) => $child->save());
            }
        });
    }

    /** The parent's code (or '' at the root) plus this category's own segment. */
    public static function buildCode(?string $parentId, ?string $codeSegment): string
    {
        $parentCode = $parentId
            ? (self::withoutGlobalScopes()->find($parentId)?->code ?? '')
            : '';

        return $parentCode.(string) $codeSegment;
    }

    /**
     * The next free numeric segment under a parent (or at the root), padded to
     * the width the parent reserves for its children: one past the highest
     * numbered sibling, falling back to the lowest gap once that overflows the
     * width. Deleted categories still own their code, so they count too.
     *
     * @return string|null null when every code of that width is taken
     */
    public static function nextCodeSegment(?string $parentId): ?string
    {
        $width = self::ROOT_CODE_LENGTH;

        if ($parentId !== null) {
            $width = self::withTrashed()->find($parentId)?->child_code_length ?? self::ROOT_CODE_LENGTH;
        }

        $highest = self::withTrashed()
            ->where('parent_id', $parentId)
            ->whereNotNull('code_segment')
            ->pluck('code_segment')
            ->filter(fn (string $segment): bool => ctype_digit($segment))
            ->map(fn (string $segment): int => (int) $segment)
            ->max() ?? 0;

        // Codes are unique across the whole table, so a flat-coded category
        // elsewhere can collide with a generated one — check against them all.
        $parentCode = self::buildCode($parentId, '');
        $taken = self::withTrashed()->pluck('code')->flip();

        $last = (10 ** $width) - 1;
        $number = $highest < $last ? $highest + 1 : 1;

        // Each miss uses up one taken code, so this ends after at most one
        // pass over the codes in use.
        for ($tries = 0; $tries <= $taken->count() && $tries < $last; $tries++) {
            $segment = str_pad((string) $number, $width, '0', STR_PAD_LEFT);

            if (! $taken->has($parentCode.$segment)) {
                return $segment;
            }

            $number = $number < $last ? $number + 1 : 1;
        }

        return null;
    }

    /** Width of a top-level category's code segment. */
    public const ROOT_CODE_LENGTH = 2;

    protected $fillable = [
        'parent_id',
        'name',
        'code_segment',
        'code',
        'item_type',
        'child_code_length',
        'description',
    ];

    protected $casts = [
        'child_code_length' => 'integer',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class, 'category_id');
    }
}
