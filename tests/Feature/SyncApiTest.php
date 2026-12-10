<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SyncApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_offline_replay_reuses_the_original_acknowledgement(): void
    {
        $restaurant = Restaurant::factory()->create();
        $user = User::factory()->create();
        $user->restaurants()->attach($restaurant->id, ['role' => 'staff']);
        $operation = (string) Str::uuid();
        $headers = [
            'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
            'X-Operation-Id' => $operation,
            'X-Operation-Timestamp' => now()->toISOString(),
        ];
        $path = "/api/v1/restaurants/{$restaurant->id}/customers";
        $customer = ['id' => (string) Str::uuid(), 'name' => 'Offline customer'];
        $first = $this->postJson($path, $customer, $headers)->assertCreated()->assertHeader('X-Operation-Acknowledged', $operation);
        $this->postJson($path, $customer, $headers)->assertCreated()->assertExactJson($first->json());
        $this->postJson($path, [...$customer, 'name' => 'Different'], $headers)->assertConflict();
        $this->assertDatabaseCount('sync_operations', 1);
        $this->assertDatabaseCount('customers', 1);
    }
}
