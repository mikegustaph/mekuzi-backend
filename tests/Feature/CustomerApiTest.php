<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_credit_and_payment_are_scoped_and_keep_history(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->create();
        $owner->restaurants()->attach($restaurant->id, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('test')->plainTextToken];
        $prefix = "/api/v1/restaurants/{$restaurant->id}";
        $customer = (string) Str::uuid();
        $data = ['id' => $customer, 'name' => 'Amina', 'telephone' => '123456789'];

        $this->postJson("$prefix/customers", $data, $headers)->assertCreated();
        $this->postJson("$prefix/customers", $data, $headers)->assertCreated();
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->getJson("$prefix/customers?q=Amina", $headers)
            ->assertJsonPath('customers.data.0.id', $customer);
        $category = $this->postJson("$prefix/menu/categories", ['name' => 'Meals'], $headers)->assertOk()->json('record.id');
        $item = $this->postJson("$prefix/menu/items", [
            'name' => 'Meal', 'menu_category_id' => $category, 'price_minor' => 1000, 'active' => true,
        ], $headers)->assertOk()->json('record.id');
        $saleInput = [
            'transaction_id' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $item, 'quantity' => 1, 'price_minor' => 1000]],
            'customer_id' => $customer, 'expected_total_minor' => 1000, 'payment_minor' => 0,
        ];
        $sale = $this->postJson("$prefix/sales", $saleInput, $headers)->assertCreated()
            ->assertJsonPath('customer_name', 'Amina')->assertJsonPath('payment_status', 'unpaid')->json('id');
        $this->getJson("$prefix/customers/$customer", $headers)->assertOk()->assertJsonPath('balance_minor', 1000);
        Auth::forgetGuards();
        $staff = User::factory()->create();
        $other = Restaurant::factory()->create();
        $staff->restaurants()->attach($restaurant->id, ['role' => 'staff']);
        $staff->restaurants()->attach($other->id, ['role' => 'staff']);
        $staffHeaders = ['Authorization' => 'Bearer '.$staff->createToken('test')->plainTextToken];
        $this->getJson("/api/v1/restaurants/{$other->id}/customers/$customer", $staffHeaders)->assertNotFound();
        $this->getJson("$prefix/sales/$sale", $staffHeaders)->assertNotFound();
        $this->getJson("$prefix/customers/$customer/sales/$sale", $staffHeaders)->assertOk();
        $this->postJson("$prefix/customers/$customer/sales/$sale/payments", [
            'transaction_id' => (string) Str::uuid(), 'amount_minor' => 700, 'method' => 'cash',
        ], $staffHeaders)->assertOk()->assertJsonPath('balance_minor', 300);
        $this->getJson("$prefix/customers/$customer", $staffHeaders)->assertJsonPath('balance_minor', 300);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('payments', 1);
    }
}
