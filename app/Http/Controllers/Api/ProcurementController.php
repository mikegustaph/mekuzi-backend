<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProcurementRequest;
use App\Models\Restaurant;
use App\Services\ProcurementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProcurementController extends Controller
{
    public function __construct(private ProcurementService $procurement) {}

    public function categories(Request $request): JsonResponse
    {
        return response()->json($this->procurement->categories($this->restaurant($request)));
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->procurement->index(
            $this->restaurant($request), $request->user(), $request->route('recordType'),
        ));
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->procurement->show(
            $this->restaurant($request), $request->user(), $request->route('recordType'), (int) $request->route('record'),
        ));
    }

    public function store(ProcurementRequest $request): JsonResponse
    {
        return response()->json($this->procurement->create(
            $this->restaurant($request), $request->user(), $request->route('recordType'), $request->validated(),
        ), 201);
    }

    public function review(ProcurementRequest $request): JsonResponse
    {
        return response()->json($this->procurement->review(
            $this->restaurant($request), $request->user(), $request->route('recordType'),
            (int) $request->route('record'), $request->validated(),
        ));
    }

    public function purchase(ProcurementRequest $request): JsonResponse
    {
        return response()->json($this->procurement->purchase(
            $this->restaurant($request), $request->user(), (int) $request->route('record'), $request->validated(),
        ));
    }

    private function restaurant(Request $request): Restaurant
    {
        return $request->attributes->get('restaurant');
    }
}
