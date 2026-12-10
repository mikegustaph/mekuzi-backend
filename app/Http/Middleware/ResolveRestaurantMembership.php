<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveRestaurantMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        $restaurant = $request->user()->restaurants()->findOrFail($request->route('restaurant'));
        $request->attributes->set('restaurant', $restaurant);

        return $next($request);
    }
}
