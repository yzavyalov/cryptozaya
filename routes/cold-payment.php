<?php
use App\Http\Controllers\ColdPaymentController;
use App\Http\Controllers\ColdPaymentPageController;
use Illuminate\Support\Facades\Route;

// This file is loaded from routes/web.php, which already uses web middleware.
if (app()->environment('local') || config('cold_payment.enabled') === true) {
    Route::middleware('cabinet')->prefix('cold-payment')->name('cold-payment.')->group(function () {
        Route::get('/{walletId}/send',[ColdPaymentPageController::class,'show'])
            ->whereNumber('walletId')->name('send');
        Route::post('/{walletId}/quote',[ColdPaymentController::class,'quote'])
            ->whereNumber('walletId')->middleware('throttle:10,1')->name('quote');
        Route::post('/{walletId}/prepare',[ColdPaymentController::class,'prepare'])
            ->whereNumber('walletId')->middleware('throttle:5,1')->name('prepare');
        Route::post('/submit',[ColdPaymentController::class,'submit'])
            ->middleware('throttle:10,1')->name('submit');
    });
}
