<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** For guests and users. A token that has expired is an error: the customer would see an empty cart and wonder. */
class OptionalLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('sanctum');

        if ($request->bearerToken() && ! $request->user()) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
