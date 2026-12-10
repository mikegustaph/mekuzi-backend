<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function __construct(private ActivityService $activity) {}

    public function records(Restaurant $restaurant): Builder
    {
        return DB::table('inventory')->where('inventory.restaurant_id', $restaurant->id);
    }

    public function ingredient(Restaurant $restaurant, array $data): object
    {
        return DB::transaction(function () use ($restaurant, $data): object {
            $this->lockRestaurant($restaurant);
            $id = $data['id'] ?? null;
            $values = Arr::except($data, 'id');
            $query = $this->records($restaurant);
            $duplicate = (clone $query)->where('name', $data['name'])->where('unit', $data['unit'])
                ->when($id, fn ($builder) => $builder->where('id', '!=', $id))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['name' => 'This ingredient and unit already exist.']);
            }
            if ($id === null) {
                $id = DB::table('inventory')->insertGetId([
                    ...$values, 'restaurant_id' => $restaurant->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $original = (clone $query)->where('id', $id)->first();
                abort_if($original === null, 404);
                abort_unless($original->unit === $data['unit'], 422, 'Create a separate ingredient to use a different unit.');
                (clone $query)->where('id', $id)->update([...$values, 'updated_at' => now()]);
            }

            return $query->where('id', $id)->first();
        });
    }

    public function adjust(Restaurant $restaurant, User $actor, int $id, array $data): object
    {
        return DB::transaction(function () use ($restaurant, $actor, $id, $data): object {
            $this->lockRestaurant($restaurant);
            $ingredient = $this->records($restaurant)->where('id', $id)->first();
            abort_if($ingredient === null, 404);
            $quantity = (int) $data['quantity_milli'];
            abort_if(in_array($data['type'], ['waste', 'spoilage'], true) && $quantity > 0, 422, 'Waste and spoilage decrease stock.');
            $this->move($restaurant, $actor, $ingredient, $quantity, $ingredient->unit_cost_minor, $data['type'], note: $data['note']);

            return $this->records($restaurant)->where('id', $id)->first();
        });
    }

    public function recipe(Restaurant $restaurant, int $menuItem, ?array $ingredients = null): array
    {
        $read = function () use ($restaurant, $menuItem): Builder {
            return DB::table('recipe_ingredients')
                ->join('recipes', 'recipes.id', '=', 'recipe_ingredients.recipe_id')
                ->join('inventory', 'inventory.id', '=', 'recipe_ingredients.inventory_id')
                ->where('recipe_ingredients.restaurant_id', $restaurant->id)->where('recipes.menu_item_id', $menuItem)
                ->select(['recipe_ingredients.inventory_id', 'recipe_ingredients.quantity_milli', 'inventory.name', 'inventory.unit']);
        };
        abort_unless(DB::table('menu_items')->where('restaurant_id', $restaurant->id)->where('id', $menuItem)->exists(), 404);
        if ($ingredients !== null) {
            DB::transaction(function () use ($restaurant, $menuItem, $ingredients): void {
                $this->lockRestaurant($restaurant);
                $ids = array_column($ingredients, 'inventory_id');
                abort_unless($this->records($restaurant)->whereIn('id', $ids)->count() === count($ids), 404);
                $recipe = DB::table('recipes')->where('restaurant_id', $restaurant->id)->where('menu_item_id', $menuItem)->value('id');
                if ($recipe === null) {
                    $recipe = DB::table('recipes')->insertGetId([
                        'restaurant_id' => $restaurant->id, 'menu_item_id' => $menuItem, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('recipe_ingredients')->where('restaurant_id', $restaurant->id)->where('recipe_id', $recipe)->delete();
                DB::table('recipe_ingredients')->insert(array_map(fn (array $item) => [
                    ...$item, 'restaurant_id' => $restaurant->id, 'recipe_id' => $recipe,
                ], $ingredients));
            });
        }

        return ['ingredients' => $read()->orderBy('inventory.name')->get()];
    }

    /** Called within checkout, with the restaurant locked. */
    public function consume(Restaurant $restaurant, User $actor, int $sale, iterable $lines): ?int
    {
        $quantities = collect($lines)->pluck('quantity', 'menu_item_id');
        $ingredients = DB::table('recipe_ingredients')->join('recipes', 'recipes.id', '=', 'recipe_ingredients.recipe_id')
            ->where('recipe_ingredients.restaurant_id', $restaurant->id)->whereIn('recipes.menu_item_id', $quantities->keys())
            ->get(['recipe_ingredients.inventory_id', 'recipe_ingredients.quantity_milli', 'recipes.menu_item_id']);
        $cost = 0;
        foreach ($ingredients->groupBy('inventory_id') as $id => $items) {
            $ingredient = $this->records($restaurant)->where('id', $id)->first();
            $used = $items->sum(fn (object $row) => $row->quantity_milli * $quantities[$row->menu_item_id]);
            $this->move($restaurant, $actor, $ingredient, -$used, $ingredient->unit_cost_minor, 'sale_consumption', $sale);
            $cost += intdiv($used * $ingredient->unit_cost_minor + 500, 1000);
        }

        return $ingredients->pluck('menu_item_id')->unique()->count() === $quantities->count() ? $cost : null;
    }

    /** Called once during purchase approval, with the restaurant locked. */
    public function receive(Restaurant $restaurant, User $actor, object $list): void
    {
        DB::table('suppliers')->insertOrIgnore([
            'restaurant_id' => $restaurant->id, 'name' => $list->supplier_name,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $supplier = DB::table('suppliers')->where('restaurant_id', $restaurant->id)
            ->where('name', $list->supplier_name)->value('id');
        $items = DB::table('shopping_list_items')->where('restaurant_id', $restaurant->id)
            ->where('shopping_list_id', $list->id)->where('actual_quantity_milli', '>', 0)->orderBy('id')->get();
        foreach ($items as $item) {
            $query = $this->records($restaurant)->where('name', $item->ingredient)->where('unit', $item->unit);
            $ingredient = $query->first();
            if ($ingredient === null) {
                $id = DB::table('inventory')->insertGetId([
                    'restaurant_id' => $restaurant->id, 'name' => $item->ingredient, 'unit' => $item->unit,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $ingredient = $this->records($restaurant)->where('id', $id)->first();
            }
            $quantity = (int) $item->actual_quantity_milli;
            $purchaseCost = intdiv($item->actual_minor * 1000 + intdiv($quantity, 2), $quantity);
            abort_if($purchaseCost > 999999999, 422, 'The purchase cost per unit is outside the supported range.');
            $this->move($restaurant, $actor, $ingredient, $quantity, $purchaseCost, 'purchase', $list->id);
            $total = $ingredient->quantity_milli + $quantity;
            $weighted = intdiv($ingredient->quantity_milli * $ingredient->unit_cost_minor + $item->actual_minor * 1000 + intdiv($total, 2), $total);
            $this->records($restaurant)->where('id', $ingredient->id)->update([
                'unit_cost_minor' => $weighted, 'supplier_id' => $supplier,
            ]);
            DB::table('shopping_list_items')->where('restaurant_id', $restaurant->id)
                ->where('id', $item->id)->update(['inventory_id' => $ingredient->id]);
        }
    }

    private function move(Restaurant $restaurant, User $actor, object $ingredient, int $quantity, int $cost, string $kind,
        ?int $reference = null, ?string $note = null): void
    {
        $new = $ingredient->quantity_milli + $quantity;
        abort_unless($new >= 0 && $new <= 999999999, 409, "Stock change is outside the available quantity for {$ingredient->name}.");
        $this->records($restaurant)->where('id', $ingredient->id)->update(['quantity_milli' => $new, 'updated_at' => now()]);
        if ($ingredient->quantity_milli > $ingredient->minimum_milli && $new <= $ingredient->minimum_milli) {
            $this->activity->notify($restaurant, 'low_inventory', $ingredient->name.' is at or below its stock threshold.', $ingredient->id);
        }
        DB::table('stock_movements')->insert([
            'restaurant_id' => $restaurant->id, 'inventory_id' => $ingredient->id, 'user_id' => $actor->id,
            'type' => $kind, 'quantity_milli' => $quantity, 'unit_cost_minor' => $cost, 'reference_id' => $reference,
            'note' => $note, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('audit_logs')->insert([
            'restaurant_id' => $restaurant->id, 'user_id' => $actor->id,
            'action' => 'inventory.'.$kind, 'reference_id' => $ingredient->id,
        ]);
    }

    private function lockRestaurant(Restaurant $restaurant): void
    {
        Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
    }
}
