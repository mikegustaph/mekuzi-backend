<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;

class ActivityService
{
    public function notify(Restaurant $restaurant, string $type, string $message, ?int $reference = null, array $users = []): void
    {
        $recipients = $restaurant->members()->where('users.active', true)
            ->where(function ($query) use ($users): void {
                $query->whereIn('restaurant_members.role', ['owner', 'admin', 'manager']);
                if ($users !== []) {
                    $query->orWhereIn('users.id', $users);
                }
            })->pluck('users.id');
        DB::table('notifications')->insert($recipients->map(fn ($user) => [
            'restaurant_id' => $restaurant->id, 'user_id' => $user, 'type' => $type, 'message' => $message,
            'reference_id' => $reference, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
    }
}
