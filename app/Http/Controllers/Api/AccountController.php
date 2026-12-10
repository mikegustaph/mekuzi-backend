<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AccountRequest;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AccountController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function register(AccountRequest $request): JsonResponse
    {
        return response()->json($this->accounts->register($request->validated()), 201);
    }

    public function login(AccountRequest $request): JsonResponse
    {
        return response()->json($this->accounts->login($request->validated()));
    }

    public function forgot(AccountRequest $request): JsonResponse
    {
        $this->accounts->forgot($request->validated('email'));

        return response()->json(['message' => 'If the email is registered, a reset code will be sent.'], 202);
    }

    public function reset(AccountRequest $request): Response
    {
        $this->accounts->reset($request->validated());

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            ...$this->accounts->profile($request->user()),
            'expires_at' => $request->user()->currentAccessToken()->expires_at->toISOString(),
        ]);
    }

    public function renew(Request $request): JsonResponse
    {
        return response()->json($this->accounts->renew($request->user()));
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }
}
