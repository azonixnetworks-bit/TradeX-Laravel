<?php

use App\Http\Controllers\Admin\Security\ContentProtectionController;
use App\Http\Controllers\Admin\Security\SecurityEventController;
use App\Http\Controllers\Admin\Security\ServerStatusController;
use App\Http\Controllers\Admin\Security\SessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/security')
    ->name('admin.security.')
    ->middleware('admin.auth')
    ->group(function (): void {
        Route::get(
            '/',
            [SecurityEventController::class, 'home']
        )
            ->name('home');

        Route::get(
            '/events',
            [SecurityEventController::class, 'index']
        )
            ->middleware('throttle:60,1')
            ->name('events');

        Route::get(
            '/server-status',
            ServerStatusController::class
        )
            ->middleware('throttle:30,1')
            ->name('server-status');

        Route::post(
            '/server-status/backups',
            [ServerStatusController::class, 'createBackup']
        )
            ->middleware('throttle:2,10')
            ->name('backups.create');

        Route::post(
            '/incidents/{incident}/resolve',
            [ServerStatusController::class, 'resolve']
        )
            ->middleware('throttle:10,1')
            ->name('incidents.resolve');

        Route::get(
            '/sessions',
            [SessionController::class, 'index']
        )
            ->middleware('throttle:60,1')
            ->name('sessions');

        Route::get(
            '/content-protection',
            [ContentProtectionController::class, 'index']
        )
            ->middleware('throttle:60,1')
            ->name('content-protection');
    });
