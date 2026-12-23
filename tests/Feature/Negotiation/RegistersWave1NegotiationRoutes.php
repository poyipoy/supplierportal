<?php

namespace Tests\Feature\Negotiation;

use App\Http\Controllers\Admin\NegotiationSettingController;
use App\Http\Controllers\NegotiationApprovalController;
use App\Http\Controllers\NegotiationOfferController;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

/**
 * Registers the Wave 1 negotiation routes exactly as the §6.1 manifest hands
 * them to Codex, but only when routes/web.php does not define them yet. Once
 * Codex registers the routes, Route::has() is true and the real ones are used.
 */
trait RegistersWave1NegotiationRoutes
{
    protected function registerWave1NegotiationRoutes(): void
    {
        $router = app('router');
        $added = false;

        if (! Route::has('negotiations.counter-offers.store')) {
            Route::middleware(['web', 'auth', 'role:purchasing', 'throttle:20,1', RequireIdempotencyKey::class])
                ->prefix('negotiations')->name('negotiations.')
                ->group(fn () => Route::post('/{negotiation}/counter-offers', [NegotiationOfferController::class, 'counter'])->name('counter-offers.store'));
            $added = true;
        }

        if (! Route::has('negotiations.counter-responses.store')) {
            Route::middleware(['web', 'auth', 'role:supplier', 'supplier.scope:import', 'throttle:20,1', RequireIdempotencyKey::class])
                ->prefix('negotiations')->name('negotiations.')
                ->group(fn () => Route::post('/{negotiation}/counter-responses', [NegotiationOfferController::class, 'respond'])->name('counter-responses.store'));
            $added = true;
        }

        if (! Route::has('negotiations.approvals.store')) {
            Route::middleware(['web', 'auth', 'role:purchasing', 'throttle:20,1', RequireIdempotencyKey::class])
                ->prefix('negotiations')->name('negotiations.')
                ->group(fn () => Route::post('/{negotiation}/approvals', [NegotiationApprovalController::class, 'store'])->name('approvals.store'));
            $added = true;
        }

        if (! Route::has('admin.negotiation-settings.edit')) {
            Route::middleware(['web', 'auth', 'role:admin', 'password.confirm'])
                ->prefix('admin')->name('admin.')
                ->group(function (): void {
                    Route::get('/negotiation-settings', [NegotiationSettingController::class, 'edit'])->name('negotiation-settings.edit');
                    Route::put('/negotiation-settings', [NegotiationSettingController::class, 'update'])
                        ->middleware('throttle:30,1')->name('negotiation-settings.update');
                });
            $added = true;
        }

        if ($added) {
            $router->getRoutes()->refreshNameLookups();
            $router->getRoutes()->refreshActionLookups();
        }
    }
}
