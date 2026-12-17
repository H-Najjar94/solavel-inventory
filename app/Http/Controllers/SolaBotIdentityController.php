<?php

namespace App\Http\Controllers;

use App\Services\Tenancy\LiveTenantResolver;
use App\Support\SolaBotIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read only. The person and the company come from the session, never from the request. */
final class SolaBotIdentityController extends Controller
{
    public function __invoke(Request $request, LiveTenantResolver $tenants): JsonResponse
    {
        $user = $request->user();
        $note = SolaBotIdentity::issue('stock', (string) config('sso.shared_secret'), (int) ($user?->central_user_id ?: $user?->id), $tenants->organizationId($request));
        abort_unless($note, 404);

        return response()->json($note)->header('Cache-Control', 'private, no-store');
    }
}
