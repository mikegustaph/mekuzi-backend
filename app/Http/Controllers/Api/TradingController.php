<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReceiptPrintRequest;
use App\Http\Requests\TradingRequest;
use App\Models\Restaurant;
use App\Services\MenuService;
use App\Services\SalesService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class TradingController extends Controller
{
    public function __construct(private MenuService $menu, private SalesService $sales) {}

    public function menu(Request $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $editable = Gate::allows('manageMenu', $restaurant);

        return response()->json($this->menu->catalog($restaurant, $editable && $request->boolean('include_inactive')));
    }

    public function category(TradingRequest $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        Gate::authorize('manageMenu', $restaurant);

        return response()->json($this->menu->save($restaurant, 'menu_categories', $request->validated()));
    }

    public function item(TradingRequest $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        Gate::authorize('manageMenu', $restaurant);

        return response()->json($this->menu->save($restaurant, 'menu_items', $request->validated()));
    }

    public function tax(TradingRequest $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        Gate::authorize('configureTax', $restaurant);
        $restaurant->sales_tax_bps = $request->validated('sales_tax_bps');
        $restaurant->save();

        return response()->json(['sales_tax_bps' => $restaurant->sales_tax_bps]);
    }

    public function sales(Request $request): JsonResponse
    {
        return response()->json($this->sales->list($this->restaurant($request), $request->user()));
    }

    public function show(Request $request, int $restaurantId, int $sale): JsonResponse
    {
        return response()->json($this->sales->detail($this->restaurant($request), $request->user(), $sale));
    }

    public function checkout(TradingRequest $request): JsonResponse
    {
        return response()->json($this->sales->create($this->restaurant($request), $request->user(), $request->validated()), 201);
    }

    public function pay(TradingRequest $request, int $restaurantId, int $sale): JsonResponse
    {
        return response()->json($this->sales->pay($this->restaurant($request), $request->user(), $sale, $request->validated()));
    }

    public function reverse(TradingRequest $request, int $restaurantId, int $sale): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        Gate::authorize('reverseSale', $restaurant);

        return response()->json($this->sales->reverse($restaurant, $request->user(), $sale, $request->validated('reason')));
    }

    public function customerSale(Request $request, int $restaurantId, string $customer, int $sale): JsonResponse
    {
        return response()->json($this->sales->detail($this->restaurant($request), $request->user(), $sale, $customer));
    }

    public function customerPayment(TradingRequest $request, int $restaurantId, string $customer, int $sale): JsonResponse
    {
        return response()->json($this->sales->pay($this->restaurant($request), $request->user(), $sale, $request->validated(), $customer));
    }

    public function customerPrint(ReceiptPrintRequest $request, int $restaurantId, string $customer, int $sale): JsonResponse
    {
        return $this->logPrint($request, $sale, $customer);
    }

    public function recordPrint(ReceiptPrintRequest $request, int $restaurantId, int $sale): JsonResponse
    {
        return $this->logPrint($request, $sale);
    }

    private function logPrint(ReceiptPrintRequest $request, int $sale, ?string $customer = null): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $detail = $this->sales->detail($restaurant, $request->user(), $sale, $customer);
        $data = $request->validated();
        if ($data['receipt_kind'] === 'payment') {
            abort_unless($detail['payments']->contains(fn ($payment) => (int) $payment->id === (int) $data['payment_id'] && $payment->type === 'payment'), 404);
        }
        if ($data['receipt_kind'] === 'refund') {
            abort_unless($detail['status'] === 'refunded', 409);
        }
        $log = [
            ...$data,
            'attempt_id' => strtolower($data['attempt_id']),
            'restaurant_id' => $restaurant->id,
            'sale_id' => $sale,
            'user_id' => $request->user()->id,
        ];
        DB::transaction(function () use ($log): void {
            $inserted = DB::table('receipt_print_logs')->insertOrIgnore([
                ...$log, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted) {
                DB::table('audit_logs')->insert([
                    'restaurant_id' => $log['restaurant_id'], 'user_id' => $log['user_id'],
                    'reference_id' => $log['sale_id'], 'action' => 'receipt.'.$log['result'],
                ]);

                return;
            }
            $existing = DB::table('receipt_print_logs')->where('restaurant_id', $log['restaurant_id'])
                ->where('attempt_id', $log['attempt_id'])->first();
            foreach ($log as $key => $value) {
                abort_unless($existing !== null && (string) $existing->{$key} === (string) $value, 409);
            }
        });

        return response()->json(['recorded' => true]);
    }

    public function dashboard(TradingRequest $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        $timezone = $restaurant->timezone;
        $today = CarbonImmutable::today($timezone);
        $from = CarbonImmutable::parse($request->validated('from', $today->toDateString()), $timezone)->startOfDay();
        $to = CarbonImmutable::parse($request->validated('to', $today->toDateString()), $timezone)->addDay()->startOfDay();
        if ($from->addDays(366)->lt($to)) {
            throw ValidationException::withMessages(['to' => 'Choose a range of up to 366 days.']);
        }
        $visible = $this->sales->sales($restaurant)
            ->when($restaurant->pivot->role === 'staff', fn ($query) => $query->where('user_id', $request->user()->id));
        $period = (clone $visible)->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());
        $completed = (clone $period)->where('status', 'completed');
        $payments = DB::table('payments')->where('restaurant_id', $restaurant->id)
            ->whereIn('sale_id', (clone $visible)->select('id'))
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc());

        $management = [];
        if ($restaurant->pivot->role !== 'staff') {
            $approvedExpenses = DB::table('expenses')->where('restaurant_id', $restaurant->id)
                ->where('status', 'approved')->whereBetween('expense_date', [$from->toDateString(), $to->subDay()->toDateString()]);
            $management = [
                'expenses_minor' => (int) (clone $approvedExpenses)->sum('amount_minor'),
                'gross_profit_minor' => (clone $completed)->whereNull('cogs_minor')->exists()
                    ? null : (int) (clone $completed)->sum(DB::raw('subtotal_minor - discount_minor')) - (int) (clone $completed)->sum('cogs_minor'),
                'stock_alerts' => DB::table('inventory')->where('restaurant_id', $restaurant->id)
                    ->whereColumn('quantity_milli', '<=', 'minimum_milli')->count(),
                'pending_approvals' => DB::table('expenses')->where('restaurant_id', $restaurant->id)->where('status', 'pending')->count()
                    + DB::table('shopping_lists')->where('restaurant_id', $restaurant->id)->whereIn('status', ['pending', 'purchase_pending'])->count(),
                'recent_expenses' => $approvedExpenses->orderByDesc('id')->limit(5)->get(['id', 'description', 'amount_minor']),
            ];
        }

        return response()->json([
            ...$management,
            'from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(),
            'today' => $today->toDateString(),
            'revenue_minor' => (int) (clone $completed)->sum(DB::raw('subtotal_minor - discount_minor')),
            'collected_minor' => (int) (clone $payments)->where('type', 'payment')->sum('amount_minor'),
            'refunded_minor' => (int) (clone $payments)->where('type', 'refund')->sum('amount_minor'),
            'balance_minor' => (int) (clone $completed)->sum(DB::raw('total_minor - paid_minor')),
            'sale_count' => $completed->count(),
            'recent_sales' => $this->sales->recent($period),
        ]);
    }

    private function restaurant(Request $request): Restaurant
    {
        return $request->attributes->get('restaurant');
    }
}
