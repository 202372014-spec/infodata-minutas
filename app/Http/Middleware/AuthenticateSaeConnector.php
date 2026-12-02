<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateSaeConnector
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.sae_sync.token');

        if (! is_string($expected) || strlen(trim($expected)) < 32) {
            return response()->json(['message' => 'La sincronización de SAE no está configurada.'], 503);
        }

        $token = $request->bearerToken();

        if (! is_string($token) || ! hash_equals($expected, $token)) {
            return response()->json(['message' => 'Conector de SAE no autorizado.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $request->headers->remove('Authorization');

        return $next($request);
    }
}
