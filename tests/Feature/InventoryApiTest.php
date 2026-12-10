<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_purchase_adds_stock_once_and_checkout_consumes_recipe_atomically(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->create();
        $owner->restaurants()->attach($restaurant->id, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('test')->plainTextToken];
        $base = "/api/v1/restaurants/{$restaurant->id}";
        $list = $this->postJson("$base/shopping-lists", [
            'transaction_id' => (string) Str::uuid(), 'name' => 'Market',
            'items' => [['ingredient' => 'Rice', 'unit' => 'kg', 'quantity_milli' => 1000, 'estimated_minor' => 600]],
        ], $headers)->assertCreated()->json('record');
        $listId = $list['id'];
        $this->postJson("$base/shopping-lists/$listId/review", ['decision' => 'approve'], $headers)->assertOk();
        $this->postJson("$base/shopping-lists/$listId/purchase", [
            'supplier_name' => 'Supplier', 'purchase_date' => now()->toDateString(),
            'items' => [['id' => $list['items'][0]['id'], 'actual_quantity_milli' => 1000, 'actual_minor' => 600]],
        ], $headers)->assertOk();
        $this->postJson("$base/shopping-lists/$listId/review", ['decision' => 'approve'], $headers)->assertOk();
        $this->postJson("$base/shopping-lists/$listId/review", ['decision' => 'approve'], $headers)->assertConflict();
        $stock = $this->getJson("$base/inventory", $headers)
            ->assertJsonPath('inventory.0.quantity_milli', 1000)->json('inventory.0.id');
        $category = $this->postJson("$base/menu/categories", ['name' => 'Meals'], $headers)->assertOk()->json('record.id');
        $item = $this->postJson("$base/menu/items", [
            'name' => 'Rice bowl', 'menu_category_id' => $category, 'price_minor' => 1000, 'active' => true,
        ], $headers)->assertOk()->json('record.id');
        $this->postJson("$base/menu/items/$item/recipe", [
            'ingredients' => [['inventory_id' => $stock, 'quantity_milli' => 250]],
        ], $headers)->assertOk();

        $sale = [
            'transaction_id' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $item, 'quantity' => 2, 'price_minor' => 1000]],
            'expected_total_minor' => 2000, 'payment_minor' => 2000, 'payment_method' => 'cash',
        ];
        $this->postJson("$base/sales", $sale, $headers)->assertCreated()->assertJsonPath('cogs_minor', 300);
        $this->postJson("$base/sales", $sale, $headers)->assertCreated();
        $this->postJson("$base/sales", [
            ...$sale, 'transaction_id' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $item, 'quantity' => 3, 'price_minor' => 1000]],
            'expected_total_minor' => 3000, 'payment_minor' => 3000,
        ], $headers)->assertConflict();
        $this->getJson("$base/inventory", $headers)->assertJsonPath('inventory.0.quantity_milli', 500);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('expenses', 0);
    }
}
