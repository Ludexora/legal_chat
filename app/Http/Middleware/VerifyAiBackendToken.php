<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAiBackendToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.ai_backend.token');

        if (! $expected) {
            return response()->json(['error' => 'AI backend token not configured.'], 500);
        }

        $incoming = $request->bearerToken() ?? $request->header('X-Api-Token');

        if (! $incoming || ! hash_equals($expected, $incoming)) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        $serviceUserId = $request->header('X-User-Id');
        if (! is_string($serviceUserId) || ! ctype_digit($serviceUserId) || (int) $serviceUserId < 1) {
            return response()->json(['error' => 'Authenticated user context is required.'], 403);
        }
        $request->attributes->set('service_user_id', (int) $serviceUserId);

        return $next($request);
    }
}
