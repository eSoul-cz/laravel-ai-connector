<?php

declare(strict_types=1);

use ESoul\LaravelAiConnector\Http\Controllers\ApprovalController;
use ESoul\LaravelAiConnector\Http\Controllers\AuthorizationController;
use ESoul\LaravelAiConnector\Http\Controllers\AuthorizationServerMetadataController;
use ESoul\LaravelAiConnector\Http\Controllers\ProtectedResourceMetadataController;
use ESoul\LaravelAiConnector\Http\Controllers\RegistrationController;
use ESoul\LaravelAiConnector\Http\Controllers\TokenController;
use ESoul\LaravelAiConnector\Http\Middleware\DenyFraming;
use Illuminate\Support\Facades\Route;

// Every route of the package sits behind the switch (config ai-connector.enabled, or the application's own): off, they are 404.
Route::middleware('ai-connector.enabled')->group(static function (): void {
    // Discovery. RFC 9728 inserts the resource's path after the well-known segment; the bare form is served as well.
    Route::get('/.well-known/oauth-protected-resource/{path?}', ProtectedResourceMetadataController::class)
        ->where('path', '.*')
        ->name('ai-connector.protected-resource');

    Route::get('/.well-known/oauth-authorization-server/{path?}', AuthorizationServerMetadataController::class)
        ->where('path', '.*')
        ->name('ai-connector.authorization-server');

    Route::prefix(trim(config()->string('ai-connector.oauth_path'), '/'))->group(static function (): void {
        if (config()->boolean('ai-connector.registration.enabled', true)) {
            Route::post('register', RegistrationController::class)
                ->middleware('throttle:ai-connector-register')
                ->name('ai-connector.register');
        }

        Route::post('token', TokenController::class)
            ->middleware('throttle:ai-connector-token')
            ->name('ai-connector.token');

        Route::middleware(['web', DenyFraming::class])->group(static function (): void {
            Route::get('authorize', AuthorizationController::class)
                ->middleware('throttle:ai-connector-authorize')
                ->name('ai-connector.authorize');

            Route::post('authorize', [ApprovalController::class, 'approve'])->name('ai-connector.approve');
            Route::delete('authorize', [ApprovalController::class, 'deny'])->name('ai-connector.deny');
        });
    });
});
