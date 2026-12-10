<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class TradingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_payment_refund_and_dashboard_use_the_stored_totals(): void
    {
        $restaurant = Restaurant::factory()->create();
        $headers = $this->membership($restaurant, 'owner');
        $prefix = "/api/v1/restaurants/{$restaurant->id}";
        $item = $this->menuItem($prefix, $headers);
        $this->postJson("$prefix/sales-tax", ['sales_tax_bps' => 1000], $headers)->assertOk();

        $input = [
            'transaction_id' => (string) Str::uuid(),
            'items' => [['menu_item_id' => $item, 'quantity' => 2, 'price_minor' => 1200]],
            'discount_minor' => 400, 'expected_total_minor' => 2200,
            'payment_minor' => 1200, 'payment_method' => 'cash', 'customer_name' => 'Visitor',
        ];
        $sale = $this->postJson("$prefix/sales", $input, $headers)->assertCreated()
            ->assertJsonPath('tax_minor', 200)->assertJsonPath('total_minor', 2200)
            ->assertJsonPath('payment_status', 'partially_paid')->json('id');
        $this->postJson("$prefix/sales", $input, $headers)->assertCreated()->assertJsonPath('id', $sale);
        $this->postJson("$prefix/sales", [...$input, 'payment_minor' => 0], $headers)->assertConflict();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('payments', 1);

        $payment = ['transaction_id' => (string) Str::uuid(), 'amount_minor' => 1000, 'method' => 'card'];
        $this->postJson("$prefix/sales/$sale/payments", [...$payment, 'amount_minor' => 1100], $headers)->assertUnprocessable();
        $this->postJson("$prefix/sales/$sale/payments", $payment, $headers)->assertOk()->assertJsonPath('balance_minor', 0);
        $this->postJson("$prefix/sales/$sale/payments", $payment, $headers)->assertOk()->assertJsonPath('payment_status', 'paid');
        $this->getJson("$prefix/sales", $headers)->assertJsonPath('sales.data.0.id', $sale)->assertJsonMissingPath('sales.data.0.request_hash');
        $print = ['attempt_id' => (string) Str::uuid(), 'transport' => 'lan', 'result' => 'acknowledged', 'receipt_kind' => 'sale'];
        $this->getJson("$prefix/sales/$sale", $headers)->assertJsonPath('receipt.duplicate', false);
        $this->postJson("$prefix/sales/$sale/print-attempts", $print, $headers)->assertOk();
        $this->postJson("$prefix/sales/$sale/print-attempts", $print, $headers)->assertOk();
        $this->assertDatabaseCount('receipt_print_logs', 1);
        $this->getJson("$prefix/sales/$sale", $headers)->assertJsonPath('receipt.duplicate', true);
        $this->getJson("$prefix/dashboard", $headers)->assertOk()->assertJsonPath('revenue_minor', 2000)->assertJsonPath('collected_minor', 2200);
        $this->postJson("$prefix/sales/$sale/reverse", ['reason' => 'Order returned'], $headers)
            ->assertOk()->assertJsonPath('status', 'refunded')->assertJsonCount(4, 'payments');
        $this->getJson("$prefix/dashboard", $headers)->assertJsonPath('refunded_minor', 2200)->assertJsonPath('revenue_minor', 0);
    }

    public function test_staff_and_restaurant_boundaries_apply_to_catalog_and_sales(): void
    {
        $restaurant = Restaurant::factory()->create();
        $other = Restaurant::factory()->create();
        $owner = $this->membership($restaurant, 'owner');
        $prefix = "/api/v1/restaurants/{$restaurant->id}";
        $item = $this->menuItem($prefix, $owner);
        $ownerSale = $this->postJson("$prefix/sales", $this->checkout($item), $owner)->assertCreated()->json('id');

        $staff = $this->membership($restaurant, 'staff');
        $this->postJson("$prefix/menu/categories", ['name' => 'Drinks'], $staff)->assertForbidden();
        $this->getJson("/api/v1/restaurants/{$other->id}/sales", $staff)->assertNotFound();
        $this->getJson("$prefix/sales/$ownerSale", $staff)->assertNotFound();
        $this->postJson("$prefix/sales/$ownerSale/reverse", ['reason' => 'Test'], $staff)->assertForbidden();
        $this->postJson("$prefix/sales", [...$this->checkout($item), 'discount_minor' => 1], $staff)->assertForbidden();
        $this->postJson("$prefix/sales", [...$this->checkout($item), 'expected_total_minor' => 1], $staff)->assertConflict();
        $this->postJson("$prefix/sales", $this->checkout($item), $staff)->assertCreated();
        $this->getJson("$prefix/dashboard", $staff)->assertJsonPath('sale_count', 1);
        $this->assertDatabaseCount('sales', 2);
    }

    private function membership(Restaurant $restaurant, string $role): array
    {
        Auth::forgetGuards();
        $user = User::factory()->create();
        $user->restaurants()->attach($restaurant->id, ['role' => $role]);

        return ['Authorization' => 'Bearer '.$user->createToken('test', ['mobile'], now()->addHour())->plainTextToken];
    }

    private function menuItem(string $prefix, array $headers): int
    {
        $category = $this->postJson("$prefix/menu/categories", ['name' => 'Coffee'], $headers)->assertOk()->json('record.id');

        return $this->postJson("$prefix/menu/items", [
            'name' => 'Latte', 'menu_category_id' => $category, 'price_minor' => 1200, 'active' => true,
        ], $headers)->assertOk()->json('record.id');
    }

    private function checkout(int $item): array
    {
        return [
            'transaction_id' => (string) Str::uuid(), 'items' => [['menu_item_id' => $item, 'quantity' => 1, 'price_minor' => 1200]],
            'expected_total_minor' => 1200, 'payment_minor' => 1200, 'payment_method' => 'cash',
        ];
    }
}
