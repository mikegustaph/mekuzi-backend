<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'currency', 'timezone', 'telephone', 'email', 'address', 'logo_url', 'receipt_footer', 'tax_number'])]
class Restaurant extends Model
{
    use HasFactory;

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'restaurant_members')
            ->withPivot('role')->withTimestamps();
    }
}
