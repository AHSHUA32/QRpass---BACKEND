<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class QrpassMonthsOnlyValidity
{
    public function handle(Request $request, Closure $next)
    {
        $request->validate(['qr_code_validity_minutes' => 'prohibited']);
        $request->merge(['qr_code_validity_minutes' => null]);
        return $next($request);
    }
}
