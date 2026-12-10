<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MenuService
{
    public function catalog(Restaurant $restaurant, bool $includeInactive): array
    {
        $categories = DB::table('menu_categories')->where('restaurant_id', $restaurant->id)->orderBy('name')->get();
        $items = DB::table('menu_items')->where('restaurant_id', $restaurant->id)
            ->when(! $includeInactive, fn ($query) => $query->where('active', true))->orderBy('name')->get();

        return ['categories' => $categories, 'items' => $items, 'sales_tax_bps' => $restaurant->sales_tax_bps];
    }

    public function save(Restaurant $restaurant, string $table, array $data): array
    {
        return DB::transaction(function () use ($restaurant, $table, $data): array {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $scoped = DB::table($table)->where('restaurant_id', $restaurant->id);
            $id = $data['id'] ?? null;
            $values = Arr::except($data, 'id');
            if ($table === 'menu_items') {
                abort_unless(DB::table('menu_categories')->where('restaurant_id', $restaurant->id)
                    ->where('id', $data['menu_category_id'])->exists(), 404);
            } elseif ((clone $scoped)->where('name', $data['name'])->when($id, fn ($query) => $query->where('id', '<>', $id))->exists()) {
                throw ValidationException::withMessages(['name' => 'A category with this name already exists.']);
            }
            if ($id === null) {
                $id = DB::table($table)->insertGetId([
                    ...$values, 'restaurant_id' => $restaurant->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $row = (clone $scoped)->where('id', $id);
                abort_unless($row->exists(), 404);
                $row->update([...$values, 'updated_at' => now()]);
            }

            return ['record' => $scoped->where('id', $id)->first()];
        });
    }
}
