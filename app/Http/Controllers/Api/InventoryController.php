<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryRequest;
use App\Models\Restaurant;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public function __construct(private InventoryService $inventory) {}

    public function index(Request $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);

        return response()->json([
            'inventory' => $this->inventory->records($restaurant)
                ->leftJoin('suppliers', 'suppliers.id', '=', 'inventory.supplier_id')
                ->orderBy('inventory.name')->get(['inventory.*', 'suppliers.name as supplier_name']),
        ]);
    }

    public function movements(Request $request, int $restaurantId, int $stock): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        abort_unless($this->inventory->records($restaurant)->where('id', $stock)->exists(), 404);

        return response()->json([
            'movements' => DB::table('stock_movements')->where('restaurant_id', $restaurant->id)
                ->where('inventory_id', $stock)->orderByDesc('id')->paginate(40),
        ]);
    }

    public function ingredient(InventoryRequest $request): JsonResponse
    {
        return response()->json(['ingredient' => $this->inventory->ingredient($this->restaurant($request), $request->validated())]);
    }

    public function adjust(InventoryRequest $request, int $restaurantId, int $stock): JsonResponse
    {
        return response()->json([
            'ingredient' => $this->inventory->adjust($this->restaurant($request), $request->user(), $stock, $request->validated()),
        ]);
    }

    public function recipe(Request $request, int $restaurantId, int $item): JsonResponse
    {
        return response()->json($this->inventory->recipe($this->restaurant($request), $item));
    }

    public function saveRecipe(InventoryRequest $request, int $restaurantId, int $item): JsonResponse
    {
        return response()->json($this->inventory->recipe($this->restaurant($request), $item, $request->validated('ingredients')));
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->attributes->get('restaurant');
        abort_if($restaurant->pivot->role === 'staff', 403);

        return $restaurant;
    }
}
