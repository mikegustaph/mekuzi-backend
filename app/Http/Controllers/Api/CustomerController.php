<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerRequest;
use App\Models\Restaurant;
use App\Services\SalesService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    public function __construct(private SalesService $sales) {}

    public function index(Request $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $query = $this->customers($restaurant);
        $search = trim($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', "%$search%")->orWhere('telephone', 'like', "%$search%");
            });
        }

        return response()->json(['customers' => $query->orderBy('name')->orderBy('id')->paginate(40)]);
    }

    public function store(CustomerRequest $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $data = $request->validated();
        $data['id'] = strtolower($data['id']);
        $customer = DB::transaction(function () use ($data, $restaurant): object {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $existing = DB::table('customers')->where('id', $data['id'])->first();
            if ($existing !== null) {
                abort_unless((int) $existing->restaurant_id === $restaurant->id, 409);
                foreach ($data as $field => $value) {
                    abort_unless((string) $existing->{$field} === (string) $value, 409, 'This customer reference is already in use.');
                }

                return $existing;
            }
            DB::table('customers')->insert([
                ...$data, 'restaurant_id' => $restaurant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('customer_accounts')->insert([
                'restaurant_id' => $restaurant->id, 'customer_id' => $data['id'], 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->customers($restaurant)->where('id', $data['id'])->first();
        });

        return response()->json(['customer' => $customer], 201);
    }

    public function update(CustomerRequest $request, int $restaurantId, string $customer): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        abort_unless(in_array($restaurant->pivot->role, ['owner', 'admin', 'manager'], true), 403);
        $query = $this->customers($restaurant)->where('id', $customer);
        abort_unless($query->exists(), 404);
        abort_unless(strtolower($request->validated('id')) === $customer, 422);
        $query->update([...Arr::except($request->validated(), 'id'), 'updated_at' => now()]);

        return response()->json(['customer' => $query->first()]);
    }

    public function show(Request $request, int $restaurantId, string $customer): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $record = $this->customers($restaurant)->where('id', $customer)->first();
        abort_if($record === null, 404);
        $query = $this->sales->sales($restaurant)->where('customer_id', $customer);

        return response()->json([
            'customer' => $record,
            'balance_minor' => (int) (clone $query)->where('status', 'completed')->sum(DB::raw('total_minor - paid_minor')),
            'sales' => $query->select([
                'id', 'status', 'currency', 'total_minor', 'paid_minor', 'created_at',
            ])->orderByDesc('id')->paginate(40),
        ]);
    }

    private function restaurant(Request $request): Restaurant
    {
        return $request->attributes->get('restaurant');
    }

    private function customers(Restaurant $restaurant): Builder
    {
        return DB::table('customers')->where('restaurant_id', $restaurant->id);
    }
}
