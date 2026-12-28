<?php

use App\Http\Controllers\Api\OperationController;
use App\Http\Controllers\Operations\CryptoWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware('webhook-verify')->group(function () {
    Route::post('/crypto/tron-webhook', [CryptoWebhookController::class, 'handle']);
    Route::get('/internal/tron-wallets', [CryptoWebhookController::class, 'tronWallets']);
    Route::post('/crypto/eth-webhook', [CryptoWebhookController::class, 'ethHandle']);
    Route::get('/internal/eth-wallets', [CryptoWebhookController::class, 'ethWallets']);
});

Route::middleware('merchant-api')->group(function () {
    Route::prefix('sandbox')->middleware('throttle:60,1')->group(function () {
        Route::post('/deposit', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'deposit']);
        Route::post('/withdraw', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'withdraw']);
        Route::post('/transactions/{id}/confirm', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'confirm'])->whereUuid('id');
        Route::post('/transactions/{id}/simulate', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'simulate'])->whereUuid('id');
        Route::post('/transactions/{id}/cancel', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'cancel'])->whereUuid('id');
        Route::get('/transactions/{id}', [\App\Http\Controllers\Api\MerchantSandboxController::class, 'show'])->whereUuid('id');
    });

    Route::get('check/internal/tron-wallets', [\App\Http\Controllers\Api\MerchantIntegrationCheckController::class, 'wallets']);
    Route::post('check/crypto/webhook', [\App\Http\Controllers\Api\MerchantIntegrationCheckController::class, 'validateWebhook']);


    Route::get('/check', function () {
        return response()->json(['message' => 'Ok. Signature accepted.']);
    });

    Route::post('/exchange-rate', [OperationController::class,'exchange']);
    Route::post('/deposit',[OperationController::class,'deposit']);
    Route::post('/withdraw',[OperationController::class,'withdraw']);
    Route::get('/withdrawals/{id}',[OperationController::class,'withdrawalStatus'])->whereUuid('id')->middleware('throttle:60,1');
    Route::get('/deposits/{id}',[OperationController::class,'depositStatus'])->whereNumber('id')->middleware('throttle:60,1');

});
