<?php

namespace App\Http\Middleware;

use App\Support\MoneyVisibility;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Masks money in JSON payloads for actors without inventory.view_financials. Fails closed on an unresolvable actor. */
final class MaskFinancials
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || ! $request->user() || MoneyVisibility::canSee($request->user())) {
            return $response;
        }
        $response->setData(MoneyVisibility::strip(json_decode($response->getContent(), true)));

        return $response;
    }
}
