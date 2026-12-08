<?php

namespace App\Http\Middleware;

use App\Support\Audit;
use Closure;
use Illuminate\Http\Request;

class CorrelationId
{
    public function handle(Request $request, Closure $next)
    {
        Audit::useCorrelationId($request->header('X-Correlation-ID'));
        $response = $next($request);
        $response->headers->set('X-Correlation-ID', Audit::correlationId());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
