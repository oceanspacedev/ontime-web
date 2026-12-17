<?php

use App\Http\Middleware\EndLegacyImpersonationSession;
use App\Services\UploadStorageException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a reverse proxy or load balancer that ends TLS, trust its forwarded headers so requests
        // count as https (signed links, redirects and asset URLs). TRUSTED_PROXIES is "*" or a comma-separated IP list.
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));

        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Livewire requests and the routes outside the panel; the panel lists the same middleware itself.
        $middleware->web(append: [EndLegacyImpersonationSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // The mobile app shows the message as is, so upload failures answer in Indonesian.
        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Ukuran foto atau lampiran terlalu besar untuk dikirim. Ambil ulang lalu coba lagi.',
                ], 413);
            }

            return null;
        });

        $exceptions->render(function (UploadStorageException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage()], 503);
            }

            return null;
        });
    })->create();
