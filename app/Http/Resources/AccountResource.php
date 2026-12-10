<?php

namespace App\Http\Resources;

use App\Enums\RestaurantRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'restaurants' => $this->restaurants->map(fn ($restaurant): array => [
                'id' => $restaurant->id,
                'name' => $restaurant->name,
                'currency' => $restaurant->currency,
                'timezone' => $restaurant->timezone,
                'receipt_header' => $restaurant->only(['name', 'telephone', 'address', 'email', 'tax_number', 'receipt_footer', 'timezone']),
                'role' => $restaurant->pivot->role,
                'permissions' => [
                    'invite_roles' => RestaurantRole::from($restaurant->pivot->role)->invitableRoles(),
                ],
            ]),
        ];
    }
}
