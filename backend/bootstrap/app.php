<?php

use App\Http\Middleware\CacheApiResponse;
use App\Http\Middleware\CompressResponse;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureInvoiceValidator;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePortal;
use App\Http\Middleware\EnsureSingleSession;
use App\Http\Middleware\EnsureSubscriptionsWritable;
use App\Http\Middleware\EnsureTrainer;
use App\Http\Middleware\EnsureTwoFactorEnrollment;
use App\Http\Middleware\InactivityLogout;
use App\Http\Middleware\InvalidateApiCache;
use App\Http\Middleware\UpdateLastActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(CompressResponse::class);
        // Toute écriture réussie invalide le cache des réponses (App\Support\ApiCache).
        $middleware->append(InvalidateApiCache::class);
        // Téléphones copiés-collés : espaces insécables et caractères invisibles nettoyés.
        $middleware->append(\App\Http\Middleware\NormalizePhoneInputs::class);

        $middleware->alias([
            'single.session' => EnsureSingleSession::class,
            'inactivity.logout' => InactivityLogout::class,
            'update.activity' => UpdateLastActivity::class,
            'permission' => EnsurePermission::class,
            'invoice.validator' => EnsureInvoiceValidator::class,
            'portal' => EnsurePortal::class,
            'subscriptions.writable' => EnsureSubscriptionsWritable::class,
            'cache.response' => CacheApiResponse::class,
            'trainer' => EnsureTrainer::class,
            'password.changed' => EnsurePasswordChanged::class,
            'two_factor.enrolled' => EnsureTwoFactorEnrollment::class,
            // P1 (01/12) : toute écriture du personnel laisse une trace au journal.
            'audit.writes' => \App\Http\Middleware\AuditWriteRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
