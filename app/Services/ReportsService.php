<?php

namespace App\Services;

use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportsService
{
    public function build(Restaurant $restaurant, array $dates): array
    {
        $today = CarbonImmutable::today($restaurant->timezone);
        $start = CarbonImmutable::parse($dates['from'] ?? $today->startOfMonth()->toDateString(), $restaurant->timezone);
        $end = CarbonImmutable::parse($dates['to'] ?? $today->toDateString(), $restaurant->timezone)->addDay();
        if ($start->addDays(366)->lt($end)) {
            throw ValidationException::withMessages(['to' => 'Choose a range of up to 366 days.']);
        }
        $rid = $restaurant->id;
        $range = fn (Builder $query, string $field) => $query->where($field, '>=', $start->utc())->where($field, '<', $end->utc());
        $localRange = fn (Builder $query, string $field) => $query->whereBetween($field, [$start->toDateString(), $end->subDay()->toDateString()]);
        $sales = $range(DB::table('sales')->where('sales.restaurant_id', $rid)->where('sales.status', 'completed'), 'sales.created_at');
        $payments = $range(DB::table('payments')->where('restaurant_id', $rid), 'created_at');
        $expenses = $localRange(DB::table('expenses')->where('expenses.restaurant_id', $rid)->where('expenses.status', 'approved'), 'expense_date');
        $purchases = $localRange(DB::table('shopping_lists')->where('shopping_lists.restaurant_id', $rid)->where('shopping_lists.status', 'purchased'), 'purchase_date');
        $allDue = DB::table('sales')->where('restaurant_id', $rid)->where('status', 'completed')->whereColumn('paid_minor', '<', 'total_minor');
        $revenue = (int) (clone $sales)->sum(DB::raw('subtotal_minor - discount_minor'));
        $cost = (int) (clone $sales)->sum('cogs_minor');
        $unknown = (clone $sales)->whereNull('cogs_minor')->count();
        $operating = (int) (clone $expenses)->sum('amount_minor');
        $purchased = (clone $purchases)->join('shopping_list_items', 'shopping_list_items.shopping_list_id', '=', 'shopping_lists.id');
        $daily = [];
        foreach ((clone $sales)->select(['sales.created_at', 'subtotal_minor', 'discount_minor'])->cursor() as $sale) {
            $day = CarbonImmutable::parse($sale->created_at, 'UTC')->setTimezone($restaurant->timezone)->toDateString();
            $daily[$day] = ($daily[$day] ?? 0) + $sale->subtotal_minor - $sale->discount_minor;
        }
        ksort($daily);
        $inventory = DB::table('inventory')->where('restaurant_id', $rid);
        $value = $inventory->get(['quantity_milli', 'unit_cost_minor'])
            ->sum(fn (object $row) => intdiv($row->quantity_milli * $row->unit_cost_minor + 500, 1000));

        return [
            'from' => $start->toDateString(), 'to' => $end->subDay()->toDateString(),
            'today' => $today->toDateString(), 'currency' => $restaurant->currency,
            'summary' => [
                'revenue_minor' => $revenue,
                'collected_minor' => (int) (clone $payments)->where('type', 'payment')->sum('amount_minor'),
                'refunded_minor' => (int) (clone $payments)->where('type', 'refund')->sum('amount_minor'),
                'receivables_minor' => (int) (clone $allDue)->sum(DB::raw('total_minor - paid_minor')),
                'expenses_minor' => $operating,
                'purchases_minor' => (int) (clone $purchased)->sum('actual_minor'),
                'known_cogs_minor' => $cost,
                'sales_without_cost' => $unknown,
                'gross_profit_minor' => $unknown === 0 ? $revenue - $cost : null,
                'profit_minor' => $unknown === 0 ? $revenue - $cost - $operating : null,
                'stock_value_minor' => $value,
            ],
            'daily' => collect($daily)->map(fn ($amount, $label) => ['label' => $label, 'amount_minor' => $amount])->values(),
            'staff' => (clone $sales)->join('users', 'users.id', '=', 'sales.user_id')->groupBy('users.id', 'users.name')
                ->selectRaw('users.name as label, sum(sales.subtotal_minor - sales.discount_minor) as amount_minor')->get(),
            'items' => (clone $sales)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
                ->groupBy('sale_items.menu_item_id', 'sale_items.name')
                ->selectRaw('sale_items.name as label, sum(sale_items.subtotal_minor) as amount_minor, sum(sale_items.quantity) as quantity')->get(),
            'methods' => (clone $payments)->groupBy('method')
                ->selectRaw("method as label, sum(case when type = 'refund' then -cast(amount_minor as signed) else amount_minor end) as amount_minor")->get(),
            'expense_categories' => (clone $expenses)->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
                ->groupBy('expense_categories.id', 'expense_categories.name')
                ->selectRaw('expense_categories.name as label, sum(expenses.amount_minor) as amount_minor')->get(),
            'debts' => (clone $allDue)->groupBy('customer_id', 'customer_name')
                ->selectRaw('customer_name as label, sum(total_minor - paid_minor) as amount_minor')->get(),
            'suppliers' => (clone $purchased)->groupBy('supplier_name')
                ->selectRaw('supplier_name as label, sum(shopping_list_items.actual_minor) as amount_minor')->get(),
            'inventory' => (clone $inventory)->select(['name as label', 'quantity_milli', 'unit', 'unit_cost_minor'])->get()
                ->map(fn (object $row) => [...(array) $row, 'amount_minor' => intdiv($row->quantity_milli * $row->unit_cost_minor + 500, 1000)]),
        ];
    }
}
