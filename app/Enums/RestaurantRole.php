<?php

namespace App\Enums;

enum RestaurantRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Manager = 'manager';
    case Staff = 'staff';

    /** @return list<string> */
    public function invitableRoles(): array
    {
        return match ($this) {
            self::Owner => [self::Admin->value, self::Manager->value, self::Staff->value],
            self::Admin => [self::Manager->value, self::Staff->value],
            self::Manager, self::Staff => [],
        };
    }
}
