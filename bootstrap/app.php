<?php

use App\Http\Middleware\RefuseBrokenText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RefuseBrokenText::class);
        $middleware->redirectGuestsTo(fn () => null); // there is no login page, the answer is 401
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);

        // Two requests with the same e-mail, SKU or code can both pass the validation.
        $exceptions->render(fn (UniqueConstraintViolationException $e) => new JsonResponse(['message' => 'This exists already.', 'code' => 'duplicate'], 409));
    })->create();
