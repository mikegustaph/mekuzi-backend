<?php

namespace App\Policies;

use App\Enums\RestaurantRole;
use App\Models\Restaurant;
use App\Models\User;

class RestaurantPolicy
{
    public function invite(User $user, Restaurant $restaurant, string $role): bool
    {
        $membership = $user->restaurants()->find($restaurant->id)?->pivot->role;

        return $membership !== null
            && in_array($role, RestaurantRole::from($membership)->invitableRoles(), true);
    }

    public function manageMenu(User $user, Restaurant $restaurant): bool
    {
        return in_array($this->role($user, $restaurant), ['owner', 'admin', 'manager'], true);
    }

    public function configureTax(User $user, Restaurant $restaurant): bool
    {
        return in_array($this->role($user, $restaurant), ['owner', 'admin'], true);
    }

    public function reverseSale(User $user, Restaurant $restaurant): bool
    {
        return $this->configureTax($user, $restaurant);
    }

    private function role(User $user, Restaurant $restaurant): ?string
    {
        return $user->restaurants()->find($restaurant->id)?->pivot->role;
    }
}
