<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyControlOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        if (!$request->isMethodSafe() && $origin !== null && $origin !== $request->getSchemeAndHttpHost()) {
            abort(403);
        }

        return $next($request);
    }
}
