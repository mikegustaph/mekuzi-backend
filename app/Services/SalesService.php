<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesService
{
    public function __construct(private InventoryService $inventory, private ActivityService $activity) {}

    public function sales(Restaurant $restaurant): Builder
    {
        return DB::table('sales')->where('restaurant_id', $restaurant->id);
    }

    public function list(Restaurant $restaurant, User $user): array
    {
        return ['sales' => $this->visible($restaurant, $user)->orderByDesc('id')->paginate(40)->through(fn (object $sale) => $this->summary($sale))];
    }

    public function detail(Restaurant $restaurant, User $user, int $saleId, ?string $customer = null): array
    {
        $sale = $this->visible($restaurant, $user, $customer)->where('id', $saleId)->first();
        abort_if($sale === null, 404);
        $detail = $this->summary($sale);

        return [
            ...$detail,
            'receipt' => [
                'number' => sprintf('R-%06d', $saleId),
                'restaurant' => $restaurant->only(['name', 'telephone', 'address', 'email', 'tax_number', 'receipt_footer', 'timezone']),
                'cashier' => User::query()->whereKey($sale->user_id)->value('name'),
                'local_time' => Carbon::parse($sale->created_at, 'UTC')
                    ->setTimezone($restaurant->timezone)->format('Y-m-d H:i:s'),
                'duplicate' => DB::table('receipt_print_logs')->where('restaurant_id', $restaurant->id)
                    ->where('sale_id', $saleId)->where('result', '!=', 'failed')->exists(),
            ],
            'items' => DB::table('sale_items')->where('restaurant_id', $restaurant->id)->where('sale_id', $saleId)->orderBy('id')->get(),
            'payments' => DB::table('payments')->where('restaurant_id', $restaurant->id)->where('sale_id', $saleId)->orderBy('id')->get(),
        ];
    }

    public function create(Restaurant $restaurant, User $user, array $data): array
    {
        $uuid = strtolower($data['transaction_id']);
        $lines = collect($data['items'])->sortBy('menu_item_id')->values();
        $digest = hash('sha256', json_encode([
            $lines->map(fn (array $line) => [(int) $line['menu_item_id'], (int) $line['quantity'], (int) $line['price_minor']])->all(),
            (int) ($data['discount_minor'] ?? 0), (int) $data['expected_total_minor'],
            (int) $data['payment_minor'], $data['payment_method'] ?? null, $data['customer_name'] ?? null, ...(! empty($data['customer_id']) ? [strtolower($data['customer_id'])] : []),
        ], JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($restaurant, $user, $data, $uuid, $lines, $digest): int {
            $current = Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $existing = $this->sales($restaurant)->where('transaction_id', $uuid)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->user_id === $user->id && hash_equals($existing->request_hash, $digest), 409, 'This checkout reference is already in use.');

                return $existing->id;
            }
            $items = DB::table('menu_items')->where('restaurant_id', $restaurant->id)->where('active', true)
                ->whereIn('id', $lines->pluck('menu_item_id'))->get()->keyBy('id');
            $rows = $lines->map(function (array $line) use ($items, $restaurant): array {
                $item = $items->get($line['menu_item_id']);
                abort_if($item === null || (int) $item->price_minor !== (int) $line['price_minor'], 409, 'The menu changed. Review current prices before checking out.');

                return [
                    'restaurant_id' => $restaurant->id, 'menu_item_id' => $item->id, 'name' => $item->name,
                    'price_minor' => $item->price_minor, 'quantity' => $line['quantity'],
                    'subtotal_minor' => $item->price_minor * $line['quantity'],
                ];
            });
            $subtotal = $rows->sum('subtotal_minor');
            $discount = (int) ($data['discount_minor'] ?? 0);
            $paid = (int) $data['payment_minor'];
            abort_if($discount > 0 && $restaurant->pivot->role === 'staff', 403);
            $this->validate($discount <= $subtotal, 'discount_minor', 'The discount exceeds the subtotal.');
            $taxable = $subtotal - $discount;
            $tax = intdiv($taxable * $current->sales_tax_bps + 5000, 10000);
            $total = $taxable + $tax;
            abort_unless($total === (int) $data['expected_total_minor'], 409, 'The sale total changed. Review the cart before checking out.');
            $this->validate($paid <= $total, 'payment_minor', 'The payment exceeds the sale total.');
            $customer = null;
            if (! empty($data['customer_id'])) {
                $customer = DB::table('customers')->where('restaurant_id', $restaurant->id)->where('id', $data['customer_id'])->first();
                abort_if($customer === null, 404);
            }
            $this->validate($paid === $total || $customer !== null || ! empty($data['customer_name']),
                'customer_name', 'Choose a customer for an outstanding balance.');
            $id = DB::table('sales')->insertGetId([
                'restaurant_id' => $restaurant->id, 'user_id' => $user->id, 'transaction_id' => $uuid, 'request_hash' => $digest,
                'customer_id' => $customer?->id,
                'customer_name' => $customer?->name ?? $data['customer_name'] ?? null, 'currency' => $restaurant->currency,
                'subtotal_minor' => $subtotal, 'discount_minor' => $discount, 'tax_minor' => $tax,
                'total_minor' => $total, 'paid_minor' => $paid, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sale_items')->insert($rows->map(fn (array $row) => [...$row, 'sale_id' => $id])->all());
            $cost = $this->inventory->consume($restaurant, $user, $id, $rows);
            $this->sales($restaurant)->where('id', $id)->update(['cogs_minor' => $cost]);
            $this->audit($restaurant, $user, $id, 'sale.created');
            if ($paid < $total) {
                $this->activity->notify($restaurant, 'customer_debt', sprintf('Sale S-%06d has an outstanding balance.', $id), $id, [$user->id]);
            }

            if ($paid > 0) {
                $this->storePayment($restaurant, $user, $id, $uuid, $paid, $data['payment_method']);
            }

            return $id;
        });

        return $this->detail($restaurant, $user, $id);
    }

    public function pay(Restaurant $restaurant, User $user, int $id, array $data, ?string $customer = null): array
    {
        DB::transaction(function () use ($restaurant, $user, $id, $data, $customer): void {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $sale = $this->visible($restaurant, $user, $customer)->where('id', $id)->lockForUpdate()->first();
            abort_if($sale === null, 404);
            $uuid = strtolower($data['transaction_id']);
            $existing = DB::table('payments')->where('restaurant_id', $restaurant->id)->where('transaction_id', $uuid)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->sale_id === $id && (int) $existing->user_id === $user->id
                    && (int) $existing->amount_minor === (int) $data['amount_minor'] && $existing->method === $data['method']
                    && $existing->type === 'payment', 409, 'This payment reference is already in use.');

                return;
            }
            abort_unless($sale->status === 'completed', 409, 'This sale is closed.');
            $this->validate($data['amount_minor'] <= $sale->total_minor - $sale->paid_minor, 'amount_minor', 'The payment exceeds the balance.');
            $this->storePayment($restaurant, $user, $id, $uuid, $data['amount_minor'], $data['method']);
            $this->sales($restaurant)->where('id', $id)->update(['paid_minor' => $sale->paid_minor + $data['amount_minor'], 'updated_at' => now()]);
            $this->activity->notify($restaurant, 'customer_payment', sprintf('A payment was recorded on sale S-%06d.', $id), $id, [$user->id]);

        });

        return $this->detail($restaurant, $user, $id, $customer);
    }

    public function reverse(Restaurant $restaurant, User $user, int $id, string $reason): array
    {
        DB::transaction(function () use ($restaurant, $user, $id, $reason): void {
            $sale = $this->sales($restaurant)->where('id', $id)->lockForUpdate()->first();
            abort_if($sale === null, 404);
            abort_unless($sale->status === 'completed', 409, 'This sale is already closed.');
            $status = $sale->paid_minor > 0 ? 'refunded' : 'cancelled';
            $original = DB::table('payments')->where('restaurant_id', $restaurant->id)->where('sale_id', $id)->where('type', 'payment')->get();
            foreach ($original as $payment) {
                $this->storePayment($restaurant, $user, $id, (string) Str::uuid(), $payment->amount_minor, $payment->method, 'refund');
            }
            $this->sales($restaurant)->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
            $this->audit($restaurant, $user, $id, 'sale.'.$status, $reason);
        });

        return $this->detail($restaurant, $user, $id);
    }

    private function visible(Restaurant $restaurant, User $user, ?string $customer = null): Builder
    {
        if ($customer !== null) {
            return $this->sales($restaurant)->where('customer_id', $customer);
        }

        return $this->sales($restaurant)->when($restaurant->pivot->role === 'staff', fn (Builder $query) => $query->where('user_id', $user->id));
    }

    private function summary(object $sale): array
    {
        return [
            ...Arr::except((array) $sale, 'request_hash'),
            'sale_number' => sprintf('S-%06d', $sale->id),
            'balance_minor' => $sale->status === 'completed' ? $sale->total_minor - $sale->paid_minor : 0,
            'payment_status' => match (true) {
                $sale->status !== 'completed' => $sale->status,
                $sale->paid_minor === $sale->total_minor => 'paid',
                $sale->paid_minor === 0 => 'unpaid',
                default => 'partially_paid',
            },
        ];
    }

    public function recent(Builder $query, int $limit = 8): array
    {
        return $query->orderByDesc('id')->limit($limit)->get()->map(fn (object $sale) => $this->summary($sale))->all();
    }

    private function storePayment(Restaurant $restaurant, User $user, int $id, string $uuid, int $amount, string $method, string $type = 'payment'): void
    {
        DB::table('payments')->insert([
            'restaurant_id' => $restaurant->id, 'sale_id' => $id, 'user_id' => $user->id, 'transaction_id' => $uuid,
            'amount_minor' => $amount, 'method' => $method, 'type' => $type, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($restaurant, $user, $id, 'sale.'.$type);
    }

    private function audit(Restaurant $restaurant, User $user, int $id, string $action, ?string $reason = null): void
    {
        DB::table('audit_logs')->insert([
            'restaurant_id' => $restaurant->id, 'user_id' => $user->id, 'action' => $action, 'reference_id' => $id, 'reason' => $reason,
        ]);
    }

    private function validate(bool $valid, string $field, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
