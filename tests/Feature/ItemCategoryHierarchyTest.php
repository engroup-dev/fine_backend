<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\OperatingUnit;
use App\Models\Role;
use App\Models\UnitBlueprint;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::create(['name' => 'Fine Foam Mfg']);

    $this->blueprint = UnitBlueprint::create([
        'name' => 'Foam Blueprint',
        'workflow_set' => [],
        'default_role_template' => [],
        'default_inventory_config' => [],
    ]);

    $this->unit = OperatingUnit::create([
        'company_id' => $this->company->id,
        'blueprint_id' => $this->blueprint->id,
        'name' => 'Foam Factory',
        'code' => 'FOAM-01',
        'unit_type' => 'foam_manufactory',
    ]);

    $this->user = User::factory()->create([
        'must_change_password' => false,
    ]);

    $this->role = Role::create([
        'name' => 'Inventory Manager',
        'slug' => 'inventory_manager',
    ]);

    UserRole::create([
        'user_id' => $this->user->id,
        'role_id' => $this->role->id,
        'operating_unit_id' => $this->unit->id,
    ]);
});

test('creating a root category derives its code from the segment alone', function () {
    $root = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson('/api/v1/item-categories', [
            'name' => 'قوالب إسفنج',
            'code_segment' => '01',
            'child_code_length' => 2,
        ]);

    $root->assertStatus(201)
        ->assertJsonPath('code_segment', '01')
        ->assertJsonPath('code', '01')
        ->assertJsonPath('parent_id', null);
});

test('creating a child category derives its code from the parent code plus its own segment', function () {
    $root = ItemCategory::create(['name' => 'قوالب إسفنج', 'code_segment' => '01']);

    $child = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson('/api/v1/item-categories', [
            'parent_id' => $root->id,
            'name' => 'قالب 14-12',
            'code_segment' => '01',
        ]);

    $child->assertStatus(201)
        ->assertJsonPath('parent_id', $root->id)
        ->assertJsonPath('code', '0101');
});

test('rejects a segment whose resulting code is already taken', function () {
    $root = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);
    ItemCategory::create(['name' => 'Existing Child', 'code_segment' => '01', 'parent_id' => $root->id]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson('/api/v1/item-categories', [
            'parent_id' => $root->id,
            'name' => 'Duplicate Child',
            'code_segment' => '01',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code_segment']);
});

test('editing a category segment recomputes its own code and cascades to descendants', function () {
    $root = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);
    $child = ItemCategory::create(['name' => 'Child', 'code_segment' => '01', 'parent_id' => $root->id]);
    $grandchild = ItemCategory::create(['name' => 'Grandchild', 'code_segment' => '01', 'parent_id' => $child->id]);

    expect($child->fresh()->code)->toBe('0101');
    expect($grandchild->fresh()->code)->toBe('010101');

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->putJson("/api/v1/item-categories/{$root->id}", [
            'code_segment' => '02',
        ]);

    $response->assertStatus(200)->assertJsonPath('code', '02');

    expect($child->fresh()->code)->toBe('0201');
    expect($grandchild->fresh()->code)->toBe('020101');
});

test('root_only filter returns only top-level categories and parent_id filter returns children', function () {
    $root = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);
    $child = ItemCategory::create(['name' => 'Child', 'code_segment' => '01', 'parent_id' => $root->id]);

    $rootList = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->getJson('/api/v1/item-categories?root_only=1');

    $rootList->assertStatus(200)
        ->assertJsonFragment(['id' => $root->id])
        ->assertJsonMissing(['id' => $child->id]);

    $childList = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->getJson("/api/v1/item-categories?parent_id={$root->id}");

    $childList->assertStatus(200)
        ->assertJsonFragment(['id' => $child->id])
        ->assertJsonMissing(['id' => $root->id]);
});

test('can update a category name without touching its code', function () {
    $category = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->putJson("/api/v1/item-categories/{$category->id}", [
            'name' => 'Root Renamed',
            'child_code_length' => 3,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('name', 'Root Renamed')
        ->assertJsonPath('code', '01')
        ->assertJsonPath('child_code_length', 3);
});

test('cannot delete a category that still has children', function () {
    $root = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);
    ItemCategory::create(['name' => 'Child', 'code_segment' => '01', 'parent_id' => $root->id]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->deleteJson("/api/v1/item-categories/{$root->id}");

    $response->assertStatus(422)
        ->assertJsonPath('code', 'CATEGORY_HAS_CHILDREN');

    expect(ItemCategory::find($root->id))->not->toBeNull();
});

test('cannot delete a category that still has inventory items', function () {
    $category = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);
    InventoryItem::create([
        'category_id' => $category->id,
        'name' => 'Foam Block',
        'code' => 'BLOCK-01',
        'item_type' => 'foam_block',
        'unit_of_measure' => 'm3',
    ]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->deleteJson("/api/v1/item-categories/{$category->id}");

    $response->assertStatus(422)
        ->assertJsonPath('code', 'CATEGORY_HAS_ITEMS');
});

test('can delete a leaf category with no children or items', function () {
    $category = ItemCategory::create(['name' => 'Root', 'code_segment' => '01']);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->deleteJson("/api/v1/item-categories/{$category->id}");

    $response->assertStatus(200);
    expect(ItemCategory::find($category->id))->toBeNull();
});

test('rejects a child segment whose length does not match the parent child_code_length', function () {
    $root = ItemCategory::create(['name' => 'قوالب إسفنج', 'code_segment' => '01', 'child_code_length' => 3]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson('/api/v1/item-categories', [
            'parent_id' => $root->id,
            'name' => 'قالب قصير',
            'code_segment' => '01',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code_segment']);
});

test('accepts a child segment whose length matches the parent child_code_length', function () {
    $root = ItemCategory::create(['name' => 'قوالب إسفنج', 'code_segment' => '01', 'child_code_length' => 3]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->postJson('/api/v1/item-categories', [
            'parent_id' => $root->id,
            'name' => 'قالب صحيح',
            'code_segment' => '001',
        ]);

    $response->assertStatus(201)->assertJsonPath('code', '01001');
});

test('rejects updating a category into a mismatched segment length for its parent', function () {
    $root = ItemCategory::create(['name' => 'Root', 'code_segment' => '01', 'child_code_length' => 3]);
    $child = ItemCategory::create(['name' => 'Child', 'code_segment' => '001', 'parent_id' => $root->id]);

    $response = $this->actingAs($this->user)
        ->withHeaders(['X-Operating-Unit-ID' => $this->unit->id])
        ->putJson("/api/v1/item-categories/{$child->id}", [
            'code_segment' => '01',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['code_segment']);
});

// The category form may leave the code out; the server then numbers the
// category itself, one past the highest-numbered sibling.
describe('automatic category codes', function () {
    beforeEach(function () {
        $this->api = fn () => $this->actingAs($this->user)->withHeaders(['X-Operating-Unit-ID' => $this->unit->id]);
    });

    test('a root category without a code gets the next free two-digit code', function () {
        ItemCategory::create(['name' => 'One', 'code_segment' => '01']);
        ItemCategory::create(['name' => 'Four', 'code_segment' => '04']);

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto'])
            ->assertCreated()
            ->assertJsonPath('code_segment', '05')
            ->assertJsonPath('code', '05');
    });

    test('the first root category is numbered 01', function () {
        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'First'])
            ->assertCreated()
            ->assertJsonPath('code', '01');
    });

    test('a child is numbered at the width its parent reserves', function () {
        $parent = ItemCategory::create(['name' => 'Parent', 'code_segment' => '04', 'child_code_length' => 3]);
        ItemCategory::create(['name' => 'Existing', 'code_segment' => '001', 'parent_id' => $parent->id]);

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto child', 'parent_id' => $parent->id])
            ->assertCreated()
            ->assertJsonPath('code_segment', '002')
            ->assertJsonPath('code', '04002');
    });

    test('a deleted category keeps its code out of circulation', function () {
        ItemCategory::create(['name' => 'Kept', 'code_segment' => '01']);
        ItemCategory::create(['name' => 'Deleted', 'code_segment' => '02'])->delete();

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto'])
            ->assertCreated()
            ->assertJsonPath('code', '03');
    });

    test('a code taken by a flat-coded category elsewhere is skipped', function () {
        ItemCategory::create(['name' => 'One', 'code_segment' => '01']);
        ItemCategory::create(['name' => 'Flat', 'code' => '02']);

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto'])
            ->assertCreated()
            ->assertJsonPath('code', '03');
    });

    test('numbering falls back to the lowest gap once the top of the range is used', function () {
        $parent = ItemCategory::create(['name' => 'Parent', 'code_segment' => '04', 'child_code_length' => 1]);
        ItemCategory::create(['name' => 'Two', 'code_segment' => '2', 'parent_id' => $parent->id]);
        ItemCategory::create(['name' => 'Nine', 'code_segment' => '9', 'parent_id' => $parent->id]);

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto', 'parent_id' => $parent->id])
            ->assertCreated()
            ->assertJsonPath('code', '041');
    });

    test('a level with no free code left is refused with a clear message', function () {
        $parent = ItemCategory::create(['name' => 'Parent', 'code_segment' => '04', 'child_code_length' => 1]);
        foreach (range(1, 9) as $n) {
            ItemCategory::create(['name' => "Child {$n}", 'code_segment' => (string) $n, 'parent_id' => $parent->id]);
        }

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'One too many', 'parent_id' => $parent->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code_segment');

        expect(ItemCategory::where('name', 'One too many')->exists())->toBeFalse();
    });

    test('the preview shows the code the next category will get', function () {
        $parent = ItemCategory::create(['name' => 'Parent', 'code_segment' => '04']);
        ItemCategory::create(['name' => 'Existing', 'code_segment' => '01', 'parent_id' => $parent->id]);

        ($this->api)()->getJson("/api/v1/item-categories/next-code?parent_id={$parent->id}")
            ->assertOk()
            ->assertExactJson(['code_segment' => '02', 'code' => '0402']);

        ($this->api)()->getJson('/api/v1/item-categories/next-code')
            ->assertOk()
            ->assertJsonPath('code', '05');

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Auto', 'parent_id' => $parent->id])
            ->assertCreated()
            ->assertJsonPath('code', '0402');
    });

    test('a code typed by hand is still honoured', function () {
        ItemCategory::create(['name' => 'One', 'code_segment' => '01']);

        ($this->api)()->postJson('/api/v1/item-categories', ['name' => 'Manual', 'code_segment' => '07'])
            ->assertCreated()
            ->assertJsonPath('code', '07');
    });
});
