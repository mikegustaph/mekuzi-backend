<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ProcurementService
{
    public function __construct(private InventoryService $inventory, private ActivityService $activity) {}

    private const CATEGORIES = ['Ingredients', 'Electricity', 'Water', 'Gas', 'Transport', 'Rent', 'Salaries', 'Repairs', 'Cleaning', 'Other'];

    public function categories(Restaurant $restaurant): array
    {
        $query = DB::table('expense_categories')->where('restaurant_id', $restaurant->id);
        if (! (clone $query)->exists()) {
            DB::table('expense_categories')->insertOrIgnore(array_map(fn (string $name) => [
                'restaurant_id' => $restaurant->id, 'name' => $name,
                'created_at' => now(), 'updated_at' => now(),
            ], self::CATEGORIES));
        }

        return ['categories' => $query->orderBy('name')->get()];
    }

    public function index(Restaurant $restaurant, User $actor, string $table): array
    {
        $records = $this->visible($restaurant, $actor, $table)->orderByDesc('id')->paginate(30)
            ->through(fn (object $row) => $this->record($row, false));

        return ['records' => $records];
    }

    public function show(Restaurant $restaurant, User $actor, string $table, int $id): array
    {
        $row = $this->visible($restaurant, $actor, $table)->where('id', $id)->first();
        abort_if($row === null, 404);
        $data = $this->record($row, true);
        if ($table === 'shopping_lists') {
            $data['items'] = $this->items($restaurant, $id)->orderBy('id')->get();
        }

        return ['record' => $data];
    }

    public function create(Restaurant $restaurant, User $actor, string $table, array $fields): array
    {
        $fields['transaction_id'] = strtolower($fields['transaction_id']);
        $hash = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($restaurant, $actor, $table, $fields, $hash): int {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $existing = $this->records($restaurant, $table)->where('transaction_id', $fields['transaction_id'])->first();
            if ($existing !== null) {
                abort_unless((int) $existing->user_id === $actor->id && hash_equals($existing->request_hash, $hash), 409);

                return $existing->id;
            }
            if ($table === 'expenses') {
                abort_unless(DB::table('expense_categories')->where('restaurant_id', $restaurant->id)
                    ->where('id', $fields['expense_category_id'])->exists(), 404);
            }
            $id = DB::table($table)->insertGetId([
                ...Arr::except($fields, 'items'),
                'request_hash' => $hash, 'restaurant_id' => $restaurant->id, 'user_id' => $actor->id,
                'currency' => $restaurant->currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($table === 'shopping_lists') {
                DB::table('shopping_list_items')->insert(array_map(fn (array $item) => [
                    ...['notes' => null], ...$item, 'restaurant_id' => $restaurant->id, 'shopping_list_id' => $id,
                ], $fields['items']));
            }
            $this->audit($restaurant, $actor, $table, $id, 'submitted');

            return $id;
        });

        return $this->show($restaurant, $actor, $table, $id);
    }

    public function review(Restaurant $restaurant, User $actor, string $table, int $id, array $fields): array
    {
        abort_if($restaurant->pivot->role === 'staff', 403);
        DB::transaction(function () use ($restaurant, $actor, $table, $id, $fields): void {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $query = $this->records($restaurant, $table)->where('id', $id);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless(in_array($row->status, ['pending', 'purchase_pending'], true), 409, 'This record has already been reviewed.');
            $approve = $fields['decision'] === 'approve';
            $status = $row->status === 'purchase_pending'
                ? ($approve ? 'purchased' : 'approved')
                : ($approve ? 'approved' : 'rejected');
            $action = $row->status === 'purchase_pending'
                ? ($approve ? 'purchase.approved' : 'purchase.rejected')
                : $status;
            if ($table === 'shopping_lists' && $status === 'purchased') {
                $this->inventory->receive($restaurant, $actor, $row);
            }
            $query->update([
                'status' => $status, 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                'review_note' => $fields['note'] ?? null, 'updated_at' => now(),
            ]);
            $this->audit($restaurant, $actor, $table, $id, $action, $fields['note'] ?? null);
            $this->activity->notify($restaurant, 'approval', sprintf('%s #%d was %s.',
                $table === 'expenses' ? 'Expense' : ($row->status === 'purchase_pending' ? 'Purchase' : 'Shopping list'),
                $id, $approve ? 'approved' : 'rejected'), $id, [$row->user_id]);

        });

        return $this->show($restaurant, $actor, $table, $id);
    }

    public function purchase(Restaurant $restaurant, User $actor, int $id, array $fields): array
    {
        DB::transaction(function () use ($restaurant, $actor, $id, $fields): void {
            $query = $this->visible($restaurant, $actor, 'shopping_lists')->where('id', $id);
            $row = (clone $query)->lockForUpdate()->first();
            abort_if($row === null, 404);
            abort_unless($row->status === 'approved', 409, 'Only approved lists can be marked purchased.');
            $items = $this->items($restaurant, $id);
            $expected = (clone $items)->pluck('id')->map(fn ($value) => (int) $value)->sort()->values()->all();
            $provided = collect($fields['items'])->pluck('id')->map(fn ($value) => (int) $value)->sort()->values()->all();
            abort_unless($expected === $provided, 422, 'Record an actual quantity and cost for each item.');
            foreach ($fields['items'] as $item) {
                abort_if((int) $item['actual_quantity_milli'] === 0 && (int) $item['actual_minor'] > 0, 422, 'An unpurchased item cannot have a cost.');
                (clone $items)->where('id', $item['id'])->update(Arr::except($item, 'id'));
            }
            $query->update([
                ...Arr::except($fields, 'items'),
                'status' => 'purchase_pending', 'review_note' => null, 'updated_at' => now(),
            ]);
            $this->audit($restaurant, $actor, 'shopping_lists', $id, 'purchase.submitted');
        });

        return $this->show($restaurant, $actor, 'shopping_lists', $id);
    }

    private function record(object $row, bool $detail): array
    {
        $data = Arr::except((array) $row, 'request_hash');
        if (! $detail) {
            unset($data['receipt_image']);
        }

        return $data;
    }

    private function audit(Restaurant $restaurant, User $actor, string $table, int $id, string $action, ?string $reason = null): void
    {
        DB::table('audit_logs')->insert([
            'restaurant_id' => $restaurant->id, 'user_id' => $actor->id, 'reference_id' => $id,
            'action' => ($table === 'expenses' ? 'expense.' : 'shopping.').$action, 'reason' => $reason,
        ]);
    }

    private function items(Restaurant $restaurant, int $id): Builder
    {
        return DB::table('shopping_list_items')->where('restaurant_id', $restaurant->id)->where('shopping_list_id', $id);
    }

    private function records(Restaurant $restaurant, string $table): Builder
    {
        return DB::table($table)->where('restaurant_id', $restaurant->id);
    }

    private function visible(Restaurant $restaurant, User $actor, string $table): Builder
    {
        return $this->records($restaurant, $table)->when($restaurant->pivot->role === 'staff',
            fn (Builder $query) => $query->where('user_id', $actor->id));
    }
}
