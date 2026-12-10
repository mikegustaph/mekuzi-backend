<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InsightsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_are_database_backed_and_notifications_can_be_read(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->create();
        $owner->restaurants()->attach($restaurant->id, ['role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$owner->createToken('test')->plainTextToken];
        $base = "/api/v1/restaurants/{$restaurant->id}";
        $category = $this->getJson("$base/expense-categories", $headers)->assertOk()->json('categories.0.id');
        $expense = $this->postJson("$base/expenses", [
            'transaction_id' => (string) Str::uuid(), 'expense_category_id' => $category,
            'description' => 'Utilities', 'amount_minor' => 4000, 'method' => 'cash',
            'expense_date' => now($restaurant->timezone)->toDateString(),
        ], $headers)->assertCreated()->json('record.id');
        $this->postJson("$base/expenses/$expense/review", ['decision' => 'approve'], $headers)->assertOk();
        $date = now($restaurant->timezone)->toDateString();
        $this->getJson("$base/reports?from=$date&to=$date", $headers)->assertOk()
            ->assertJsonPath('summary.expenses_minor', 4000)
            ->assertJsonPath('summary.profit_minor', -4000);
        $id = $this->getJson("$base/notifications", $headers)->assertOk()
            ->assertJsonPath('unread', 1)->json('notifications.data.0.id');
        $this->postJson("$base/notifications/$id/read", [], $headers)->assertOk();
        $this->getJson("$base/notifications", $headers)->assertJsonPath('unread', 0);
        $this->getJson("$base/audit", $headers)->assertJsonPath('events.data.0.action', 'expense.approved');
    }
}
