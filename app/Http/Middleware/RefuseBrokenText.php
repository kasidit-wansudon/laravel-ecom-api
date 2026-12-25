<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** One name that is not UTF-8 in the table, and every list that contains it is a crash. */
class RefuseBrokenText
{
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->input();
        array_walk_recursive($input, function (mixed $value) {
            if (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                abort(400, 'The text is not valid UTF-8 or contains a NUL character.');
            }
        });

        return $next($request);
    }
}
