<?php

declare(strict_types=1);

use App\Infrastructure\Http\Controllers\AiConnector\ConnectedAssistantsController;
use App\Infrastructure\Http\Middleware\EnsureConnectedAssistantsAccess;
use Illuminate\Support\Facades\Route;

// The "Connected assistants" page of the AI connector (addon `ai-connector`, layer `inertia`), loaded by routes/web.php. It is for people
// who may use the connector (EnsureConnectedAssistantsAccess); what each one may do is decided by the commands and the query.
Route::middleware(['auth', EnsureConnectedAssistantsAccess::class])
    ->prefix('connected-assistants')
    ->name('ai-connector.assistants.')
    ->controller(ConnectedAssistantsController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('connector', 'switchOn')->name('switch-on');
        Route::delete('connector', 'switchOff')->name('switch-off');
        Route::put('users/{userId}/block', 'block')->whereNumber('userId')->name('block');
        Route::delete('users/{userId}/block', 'unblock')->whereNumber('userId')->name('unblock');
        Route::delete('clients/{clientId}', 'revokeClient')->name('revoke-client');
        Route::delete('{userId}/{clientId}', 'revoke')->whereNumber('userId')->name('revoke');
    });
