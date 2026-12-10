<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcurementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_and_purchase_follow_separate_approval_flows(): void
    {
        $restaurant = Restaurant::factory()->create();
        $staff = User::factory()->create();
        $owner = User::factory()->create();
        $staff->restaurants()->attach($restaurant->id, ['role' => 'staff']);
        $owner->restaurants()->attach($restaurant->id, ['role' => 'owner']);
        $staffHeaders = ['Authorization' => 'Bearer '.$staff->createToken('test')->plainTextToken];
        $ownerHeaders = ['Authorization' => 'Bearer '.$owner->createToken('test')->plainTextToken];
        $base = "/api/v1/restaurants/{$restaurant->id}";

        $category = $this->getJson("$base/expense-categories", $staffHeaders)->assertOk()->json('categories.0.id');
        $expense = $this->postJson("$base/expenses", [
            'transaction_id' => (string) Str::uuid(), 'expense_category_id' => $category,
            'description' => 'Store supplies', 'amount_minor' => 1500, 'method' => 'cash',
            'expense_date' => now()->toDateString(),
        ], $staffHeaders)->assertCreated()->assertJsonPath('record.status', 'pending')->json('record.id');
        $this->postJson("$base/expenses/$expense/review", ['decision' => 'approve'], $staffHeaders)->assertForbidden();

        $list = $this->postJson("$base/shopping-lists", [
            'transaction_id' => (string) Str::uuid(), 'name' => 'Market run',
            'items' => [['ingredient' => 'Rice', 'unit' => 'kg', 'quantity_milli' => 3000, 'estimated_minor' => 700]],
        ], $staffHeaders)->assertCreated()->json('record');
        $id = $list['id'];
        $purchase = [
            'purchase_date' => now()->toDateString(), 'supplier_name' => 'Market',
            'items' => [['id' => $list['items'][0]['id'], 'actual_quantity_milli' => 3000, 'actual_minor' => 800]],
        ];
        $this->postJson("$base/shopping-lists/$id/purchase", $purchase, $staffHeaders)->assertConflict();
        Auth::forgetGuards();
        $this->postJson("$base/expenses/$expense/review", ['decision' => 'approve'], $ownerHeaders)
            ->assertOk()->assertJsonPath('record.status', 'approved');
        $this->postJson("$base/shopping-lists/$id/review", ['decision' => 'approve'], $ownerHeaders)
            ->assertOk()->assertJsonPath('record.status', 'approved');
        Auth::forgetGuards();
        $this->postJson("$base/shopping-lists/$id/purchase", $purchase, $staffHeaders)
            ->assertOk()->assertJsonPath('record.status', 'purchase_pending');
        Auth::forgetGuards();
        $this->postJson("$base/shopping-lists/$id/review", ['decision' => 'approve'], $ownerHeaders)
            ->assertOk()->assertJsonPath('record.status', 'purchased');
        $this->postJson("$base/shopping-lists/$id/review", ['decision' => 'approve'], $ownerHeaders)->assertConflict();
        $this->assertDatabaseCount('expenses', 1);
    }
}
