<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

use App\Http\Middleware\CheckUserStatus;
use App\Http\Middleware\TeamMiddleware;  // <--- You were missing this
use App\Http\Middleware\AdminMiddleware; // <--- You are likely missing this too!
use App\Http\Middleware\ExcludeDemoData;
use App\Models\Client;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'team' => TeamMiddleware::class,
            'check.status' => CheckUserStatus::class,
            'demo.exclude' => ExcludeDemoData::class,
        ]);

        // Apply globally to web routes
        $middleware->web(append: [
            CheckUserStatus::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Demo Mode: a demo page that was left open until its session ended would answer the next click with
        // the bare "Page Expired" (419) screen. The demo has nothing worth keeping, so just start it over.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $request->is('client/*')) {
                return null;
            }

            $token = $request->route('token');

            if (is_string($token) && Client::where('share_token', $token)->where('is_demo', true)->exists()) {
                return redirect()->route('demo.show')->with('success', 'The demo was restarted. Go ahead and try it again.');
            }

            return null;
        });
    })->create();
