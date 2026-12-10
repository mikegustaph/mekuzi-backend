<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\RestaurantInvitation;
use App\Models\User;
use App\Notifications\AccessCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvitationService
{
    public function __construct(private ActivityService $activity) {}

    public function send(Restaurant $restaurant, User $actor, string $email, string $role): void
    {
        DB::transaction(function () use ($restaurant, $actor, $email, $role): void {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            if ($restaurant->members()->where('users.email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already belongs to the restaurant.']);
            }
            $code = Str::random(64);
            RestaurantInvitation::query()->updateOrCreate(
                ['restaurant_id' => $restaurant->id, 'email' => $email],
                [
                    'invited_by' => $actor->id,
                    'role' => $role,
                    'token_hash' => hash('sha256', $code),
                    'expires_at' => now()->addDays(2),
                    'accepted_at' => null,
                ],
            );
            DB::table('audit_logs')->insert([
                'user_id' => $actor->id, 'restaurant_id' => $restaurant->id, 'action' => 'staff.invited',
            ]);
            $this->activity->notify($restaurant, 'staff_activity', 'A team invitation was sent.');
            Notification::route('mail', $email)->notify(new AccessCode($code, $restaurant->name));
        });
    }

    public function accept(User $user, string $code): void
    {
        DB::transaction(function () use ($user, $code): void {
            $hash = hash('sha256', $code);
            $restaurantId = RestaurantInvitation::query()->where('token_hash', $hash)->value('restaurant_id');
            if ($restaurantId !== null) {
                Restaurant::query()->lockForUpdate()->findOrFail($restaurantId);
            }
            $invitation = RestaurantInvitation::query()->where('token_hash', $hash)
                ->where('email', $user->email)->whereNull('accepted_at')
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($invitation === null) {
                throw ValidationException::withMessages(['invitation' => 'The invitation code is invalid or expired.']);
            }
            $user->restaurants()->syncWithoutDetaching(
                $user->restaurants()->whereKey($invitation->restaurant_id)->exists()
                    ? [] : [$invitation->restaurant_id => ['role' => $invitation->role]],
            );
            $invitation->update(['accepted_at' => now()]);
            $this->activity->notify($invitation->restaurant, 'staff_activity', 'A team member accepted their invitation.');

            DB::table('audit_logs')->insert([
                'user_id' => $user->id, 'restaurant_id' => $invitation->restaurant_id, 'action' => 'staff.joined',
            ]);
        });
    }
}
