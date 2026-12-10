<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deja pasar solo llaves con permiso de escritura y atadas a un cliente.
 * Va después de `api.key`, que ya autenticó la llave.
 */
class EnsureApiKeyCanWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = $request->attributes->get('api_key');

        if (! $apiKey instanceof ApiKey || ! $apiKey->canWrite()) {
            return response()->json(['message' => 'Esta API key es de solo lectura.'], 403);
        }

        return $next($request);
    }
}
