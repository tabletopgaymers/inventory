<?php

use App\Http\Controllers\ReleaseInfoController;
use App\Http\Middleware\CheckApplicationSession;
use App\Http\Middleware\CheckBaseline;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            Route::get('/release-info', ReleaseInfoController::class)->name('release-info');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(CheckBaseline::class);
        $middleware->trimStrings(except: ['first_name', 'last_name', 'mobile_number', 'mailing_address']);
        $middleware->web(append: [CheckApplicationSession::class]);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, CheckApplicationSession::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->isMethod('GET') && ! $request->expectsJson() && ! $request->is('api/*')
                && in_array($exception->getStatusCode(), [403, 404], true)) {
                return response()->view('errors.page-unavailable', [], $exception->getStatusCode());
            }

            return null;
        });
        // Provider responses and SQL bindings may contain private data. Authentication
        // routes handle safe restart errors; database diagnostics stay out of logs.
        $exceptions->dontReport([QueryException::class]);
        $exceptions->report(function (PDOException $exception) {
            if (CheckBaseline::isSessionFailure($exception, request())) {
                return false;
            }

            return null;
        });
        $exceptions->render(function (PDOException $exception, Request $request) {
            if (CheckBaseline::isSessionFailure($exception, $request)) {
                return CheckBaseline::sessionFailureResponse($request);
            }

            return null;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
