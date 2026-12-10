<?php

namespace App\Http\Middleware;

use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class AcknowledgeOfflineOperation
{
    private const ROUTES = [
        'trading.sale', 'trading.payment', 'trading.customer-payment', 'customer.create',
        'procurement.expense', 'procurement.shopping', 'receipt.attempt', 'receipt.customer-attempt',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('X-Operation-Id')) {
            return $next($request);
        }
        $name = $request->route()->getName();
        abort_unless(in_array($name, self::ROUTES, true), 422, 'This action cannot be synchronized.');
        $metadata = Validator::validate([
            'operation_id' => $request->header('X-Operation-Id'),
            'timestamp' => $request->header('X-Operation-Timestamp'),
        ], ['operation_id' => ['required', 'uuid'], 'timestamp' => ['required', 'date']]);
        $restaurant = $request->attributes->get('restaurant');
        $actor = $request->user()->id;
        $uuid = strtolower($metadata['operation_id']);
        $hash = hash('sha256', $request->getPathInfo()."\n".$request->getContent());

        return DB::transaction(function () use ($request, $next, $name, $actor, $uuid, $hash, $restaurant, $metadata): Response {
            Restaurant::query()->lockForUpdate()->findOrFail($restaurant->id);
            $previous = DB::table('sync_operations')->where('restaurant_id', $restaurant->id)->where('operation_id', $uuid)->first();
            if ($previous !== null) {
                abort_unless((int) $previous->user_id === $actor && hash_equals($previous->request_hash, $hash), 409, 'This operation ID belongs to another submission.');

                return response($previous->acknowledgement, $previous->status_code, ['Content-Type' => 'application/json', 'X-Operation-Acknowledged' => $uuid]);
            }
            $response = $next($request);
            if ($response->isSuccessful()) {
                DB::table('sync_operations')->insert([
                    'restaurant_id' => $restaurant->id, 'user_id' => $actor, 'operation_id' => $uuid,
                    'local_timestamp' => CarbonImmutable::parse($metadata['timestamp'])->utc()->format('Y-m-d H:i:s'),
                    'operation_type' => $name, 'request_hash' => $hash,
                    'status_code' => $response->getStatusCode(), 'acknowledgement' => $response->getContent(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $response->headers->set('X-Operation-Acknowledged', $uuid);
            }

            return $response;
        });
    }
}
