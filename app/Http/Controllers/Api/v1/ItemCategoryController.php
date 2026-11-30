<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\ItemCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ItemCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ItemCategory::query();

        if ($request->has('search') && filled($request->query('search'))) {
            $search = (string) $request->query('search');
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('root_only')) {
            $query->whereNull('parent_id');
        } elseif ($request->filled('parent_id')) {
            $query->where('parent_id', (string) $request->query('parent_id'));
        }

        return response()->json($query->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Two ways to set the code: pass `code_segment` and it's derived
            // from the parent's code (see ItemCategory::buildCode) — the path
            // the hierarchical categories UI uses; or pass a flat `code`
            // directly for a category that doesn't participate in the
            // segment system (legacy behaviour, e.g. SystemBootstrapSeeder).
            'parent_id' => ['nullable', 'uuid', 'exists:item_categories,id'],
            'name' => ['required', 'string', 'max:255'],
            // Sending neither lets the server number the category itself: the
            // next free segment under its parent.
            'code_segment' => ['nullable', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:50', 'unique:item_categories,code'],
            'item_type' => ['nullable', 'string', 'in:raw_material,foam_block,cut_template_piece,slice,byproduct_fill,furniture_finished_good,packaging,barrel,pallet'],
            'child_code_length' => ['nullable', 'integer', 'min:1', 'max:10'],
            'description' => ['nullable', 'string'],
        ]);

        $category = DB::transaction(function () use ($validated): ItemCategory {
            $parentId = $validated['parent_id'] ?? null;

            if (! isset($validated['code_segment']) && ! isset($validated['code'])) {
                $validated['code_segment'] = $this->nextCodeSegmentOrFail($parentId);
            }

            if (isset($validated['code_segment'])) {
                $this->assertCodeSegmentLength($parentId, $validated['code_segment']);
                $this->assertCodeAvailable(ItemCategory::buildCode($parentId, $validated['code_segment']));
            }

            return ItemCategory::create($validated);
        });

        return response()->json($category, 201);
    }

    /**
     * The code a new category would get if created now without one — lets the
     * form show the number before saving. Creation numbers it again, so two
     * people looking at the same preview still get different codes.
     */
    public function nextCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'parent_id' => ['nullable', 'uuid', 'exists:item_categories,id'],
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $segment = $this->nextCodeSegmentOrFail($parentId);

        return response()->json([
            'code_segment' => $segment,
            'code' => ItemCategory::buildCode($parentId, $segment),
        ]);
    }

    /** @throws ValidationException when the parent has no free code left at its reserved width. */
    private function nextCodeSegmentOrFail(?string $parentId): string
    {
        return ItemCategory::nextCodeSegment($parentId) ?? throw ValidationException::withMessages([
            'code_segment' => ['No free category code is left at this level. Increase the parent category\'s child code length, or enter a code manually.'],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $category = ItemCategory::findOrFail($id);

        return response()->json($category);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $category = ItemCategory::findOrFail($id);

        $validated = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'uuid', 'exists:item_categories,id', "not_in:{$id}"],
            'name' => ['sometimes', 'string', 'max:255'],
            'code_segment' => ['sometimes', 'required', 'string', 'max:50'],
            // Only reachable for a category that isn't using the segment
            // system (its code_segment is null) — otherwise code is derived
            // and this field is ignored, same as on create.
            'code' => ['sometimes', 'string', 'max:50', "unique:item_categories,code,{$id}"],
            'item_type' => ['nullable', 'string', 'in:raw_material,foam_block,cut_template_piece,slice,byproduct_fill,furniture_finished_good,packaging,barrel,pallet'],
            'child_code_length' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'description' => ['nullable', 'string'],
        ]);

        $usesSegment = array_key_exists('code_segment', $validated) || $category->code_segment !== null;

        if ($usesSegment) {
            $nextParentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $category->parent_id;
            $nextSegment = $validated['code_segment'] ?? $category->code_segment;

            $this->assertCodeSegmentLength($nextParentId, $nextSegment);
            $this->assertCodeAvailable(
                ItemCategory::buildCode($nextParentId, $nextSegment),
                excludeId: $id,
            );
        }

        $category->update($validated);

        return response()->json($category);
    }

    /** @throws ValidationException when the segment doesn't match the parent's reserved width. */
    private function assertCodeSegmentLength(?string $parentId, string $codeSegment): void
    {
        if ($parentId === null) {
            return;
        }

        $parent = ItemCategory::withoutGlobalScopes()->find($parentId);

        if ($parent?->child_code_length === null || strlen($codeSegment) === $parent->child_code_length) {
            return;
        }

        throw ValidationException::withMessages([
            'code_segment' => ["Category code must be exactly {$parent->child_code_length} character(s) long to match the parent category's child code length."],
        ]);
    }

    /** @throws ValidationException when another category already owns the computed code. */
    private function assertCodeAvailable(string $code, ?string $excludeId = null): void
    {
        $taken = ItemCategory::withoutGlobalScopes()
            ->where('code', $code)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'code_segment' => ["The resulting code '{$code}' is already used by another category."],
            ]);
        }
    }

    public function destroy(string $id): JsonResponse
    {
        $category = ItemCategory::findOrFail($id);

        if ($category->children()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a category that still has sub-categories.',
                'code' => 'CATEGORY_HAS_CHILDREN',
            ], 422);
        }

        if ($category->items()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a category that still has inventory items assigned to it.',
                'code' => 'CATEGORY_HAS_ITEMS',
            ], 422);
        }

        $category->delete();

        return response()->json(['message' => 'Item category deleted successfully.']);
    }
}
