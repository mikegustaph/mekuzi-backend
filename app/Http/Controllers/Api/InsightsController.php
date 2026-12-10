<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Services\ReportsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InsightsController extends Controller
{
    public function reports(Request $request, ReportsService $reports): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        abort_if($restaurant->pivot->role === 'staff', 403);
        $dates = $request->validate([
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return response()->json($reports->build($restaurant, $dates));
    }

    public function notifications(Request $request): JsonResponse
    {
        $query = DB::table('notifications')->where('restaurant_id', $this->restaurant($request)->id)
            ->where('user_id', $request->user()->id);

        return response()->json([
            'unread' => (clone $query)->whereNull('read_at')->count(),
            'notifications' => $query->orderByDesc('id')->paginate(40),
        ]);
    }

    public function readNotification(Request $request, int $restaurantId, int $notification): JsonResponse
    {
        $query = DB::table('notifications')->where('restaurant_id', $this->restaurant($request)->id)
            ->where('user_id', $request->user()->id)->where('id', $notification);
        abort_unless((clone $query)->exists(), 404);
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['read' => true]);
    }

    public function audit(Request $request): JsonResponse
    {
        $restaurant = $this->restaurant($request);
        abort_unless(in_array($restaurant->pivot->role, ['owner', 'admin'], true), 403);

        return response()->json(['events' => DB::table('audit_logs')->where('audit_logs.restaurant_id', $restaurant->id)
            ->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')->orderByDesc('audit_logs.id')
            ->paginate(40, ['audit_logs.*', 'users.name as actor'])]);
    }

    private function restaurant(Request $request): Restaurant
    {
        return $request->attributes->get('restaurant');
    }
}
