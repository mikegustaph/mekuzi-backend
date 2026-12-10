<?php

namespace App\Http\Controllers\Api;

use App\Enums\RestaurantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AccountRequest;
use App\Services\AccountService;
use App\Services\InvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class RestaurantController extends Controller
{
    public function __construct(private InvitationService $invitations) {}

    public function show(Request $request): JsonResponse
    {
        $restaurant = $request->attributes->get('restaurant');

        return response()->json([
            ...$restaurant->only(['id', 'name', 'currency', 'timezone']),
            'role' => $restaurant->pivot->role,
            'permissions' => [
                'invite_roles' => RestaurantRole::from($restaurant->pivot->role)->invitableRoles(),
            ],
        ]);
    }

    public function invite(AccountRequest $request): JsonResponse
    {
        $restaurant = $request->attributes->get('restaurant');
        $role = $request->validated('role');
        Gate::authorize('invite', [$restaurant, $role]);
        $this->invitations->send($restaurant, $request->user(), $request->validated('email'), $role);

        return response()->json(['message' => 'Invitation queued for delivery.'], 202);
    }

    public function accept(AccountRequest $request, AccountService $accounts): JsonResponse
    {
        $this->invitations->accept($request->user(), $request->validated('invitation'));

        return response()->json($accounts->profile($request->user()));
    }
}
