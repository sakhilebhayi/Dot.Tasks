<?php

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UseTeamClock;
use App\Services\Guardian\ErrorCounter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so the health check, error pages, Livewire requests and /csp-report carry the headers too.
        $middleware->append(SecurityHeaders::class);
        // R-81: first, a signed-in person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED; it
        // does nothing for a guest). It runs before the clock and the company check, so a person who has just lost a
        // company sees the dates of, and is asked about, a workspace they still have.
        $middleware->web(append: [FollowBusinessContext::class, UseTeamClock::class, EnsureCompanyEntitled::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Feeds the Guardian's hourly error counter. The counter swallows its own failures, so this cannot break reporting.
        $exceptions->report(function (Throwable $e): void {
            app(ErrorCounter::class)->record($e);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
