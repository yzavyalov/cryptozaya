<?php

use App\Http\Controllers\Api\CallbackController;
use App\Http\Controllers\BalanceController;
use App\Http\Controllers\LogoutController;
use App\Http\Controllers\MerchantController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\Operations\SendMoneyController;
use App\Http\Controllers\Operations\TopUpController;
use App\Http\Controllers\Operations\WithdrawDepositsController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ColdWalletController;

Route::get('/', [PageController::class,'index'])->name('index');

// Public checkout capability: no cabinet session, no mutation or CSRF form.
Route::prefix('pay')->middleware('throttle:300,1')->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
])->group(function () {
    Route::get('/{token}', [\App\Http\Controllers\MerchantCheckoutController::class,'show'])
        ->where('token','[a-f0-9]{64}')->name('merchant.checkout');
    Route::get('/{token}/status', [\App\Http\Controllers\MerchantCheckoutController::class,'progress'])
        ->where('token','[a-f0-9]{64}')->name('merchant.checkout.status');
});

// Read-only sandbox checkout. No session and no real payment instructions.
Route::prefix('sandbox-pay')->middleware('throttle:120,1')->withoutMiddleware([
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
])->group(function () {
    Route::get('/{id}/{token}', [\App\Http\Controllers\MerchantSandboxCheckoutController::class,'show'])
        ->whereUuid('id')->where('token','[a-f0-9]{64}')->name('sandbox.checkout');
    Route::get('/{id}/{token}/status', [\App\Http\Controllers\MerchantSandboxCheckoutController::class,'progress'])
        ->whereUuid('id')->where('token','[a-f0-9]{64}')->name('sandbox.checkout.status');
});

Route::middleware(['cabinet'])->group(function (){
    Route::get('/cabinet', [PageController::class, 'cabinet'])->name('cabinet');
    Route::post('/logout', LogoutController::class)->name('logout');
    Route::get('/documentation',[PageController::class,'documentation'])->name('documentation');
    Route::get('/cold-wallet-guide/recovery-download', [\App\Http\Controllers\ColdWalletGuideController::class, 'download'])
        ->name('cold-wallet.guide.download');
    Route::get('/cold-wallet-guide/{language?}', [\App\Http\Controllers\ColdWalletGuideController::class, 'show'])
        ->whereIn('language', ['en', 'ru'])
        ->name('cold-wallet.guide');


    //Registration
    //users
    Route::get('/add-new-user',[PageController::class,'newUser'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('new-user');
    Route::post('/create-user',[UserController::class,'createUser'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('create-user');
    Route::get('/all-users',[UserController::class,'index'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('all-users');


    Route::get('/show-keys',[\App\Http\Controllers\ShowKeysController::class,'form'])->name('show-keys');
    Route::post('/show-keys',[\App\Http\Controllers\ShowKeysController::class,'show'])->name('show-form');

    //merchants
    Route::get('/add-new-merchant',[MerchantController::class,'createMerchantForm'])->name('new-merchant');
    Route::post('/create-merchant',[MerchantController::class,'createMerchant'])->name('create-merchant');
    Route::get('/my-merchants',[MerchantController::class,'myMerchants'])->name('my-merchants');
    Route::get('/my-merchants/{merchant}/integration', [\App\Http\Controllers\MerchantCabinetController::class,'index'])
        ->whereNumber('merchant')->name('merchant.integration');
    Route::post('/my-merchants/{merchant}/integration', [\App\Http\Controllers\MerchantCabinetController::class,'save'])
        ->whereNumber('merchant')->middleware('throttle:6,1')->name('merchant.integration.save');
    Route::post('/my-merchants/{merchant}/token/{action}', [\App\Http\Controllers\MerchantCabinetController::class,'token'])
        ->whereNumber('merchant')->whereIn('action',['issue','reveal','download'])->middleware('throttle:6,1')->name('merchant.token');

    Route::get('/my-merchants/{merchant}/finance', [\App\Http\Controllers\MerchantFinanceController::class,'index'])
        ->whereNumber('merchant')->name('merchant.finance');
    Route::post('/my-merchants/{merchant}/finance/wallet', [\App\Http\Controllers\MerchantFinanceController::class,'provision'])
        ->whereNumber('merchant')->middleware('throttle:6,1')->name('merchant.finance.wallet');
    Route::post('/my-merchants/{merchant}/finance/refresh', [\App\Http\Controllers\MerchantFinanceController::class,'refresh'])
        ->whereNumber('merchant')->middleware('throttle:30,1')->name('merchant.finance.refresh');
    Route::post('/my-merchants/{merchant}/finance/funding/{action}', [\App\Http\Controllers\MerchantFinanceController::class,'funding'])
        ->whereNumber('merchant')->whereIn('action',['manual','configure','disable','cancel'])->middleware('throttle:6,1')->name('merchant.finance.funding');
    Route::get('/all-merchants',[MerchantController::class,'allMerchants'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('all-merchants');
    Route::get('/all-merchant-transactions',[MerchantController::class,'transcationHistory'])->name('all-merchant-transactions');
    Route::get('/all-merchant-deposits',[MerchantController::class,'allDeposits'])->name('all-deposits');
    Route::post('/withdraw-deposits', static fn () => abort(410, 'Legacy operation disabled'))->name('withdraw.deposits');
    Route::get('/send-callback', static fn () => abort(410, 'Legacy operation disabled'))->name('send-callback');
    Route::get('send-transaction-callback/{id}', static fn () => abort(410, 'Legacy operation disabled'))->name('send-transaction-callback');
    Route::get('merchants-main-wallets',[PageController::class,'merchantMainWallet'])->name('merchants-main-wallets');


    Route::get('/recipients', [\App\Http\Controllers\Operations\RecipientsController::class,'index'])->name('recipients.index');
    Route::post('/recipients/{id}/label', [\App\Http\Controllers\Operations\RecipientsController::class,'label'])->whereUuid('id')->name('recipients.label');
    Route::get('/recipients/{id}/send', [\App\Http\Controllers\Operations\RecipientsController::class,'select'])->whereUuid('id')->middleware('throttle:10,1')->name('recipients.select');

    Route::get('/transactions', [\App\Http\Controllers\Operations\FinancialHistoryController::class,'index'])->name('transactions.index');
    Route::get('/financial-monitor', [\App\Http\Controllers\Operations\FinancialHistoryController::class,'index'])->name('financial.monitor');
    Route::get('/sandbox', [\App\Http\Controllers\Operations\SandboxCabinetController::class,'index'])->name('sandbox.index');
    Route::post('/sandbox', [\App\Http\Controllers\Operations\SandboxCabinetController::class,'create'])->middleware('throttle:30,1')->name('sandbox.create');
    Route::post('/sandbox/callback-settings', [\App\Http\Controllers\Operations\SandboxCabinetController::class,'saveCallback'])->middleware('throttle:10,1')->name('sandbox.callback-settings');
    Route::post('/sandbox/{id}/{action}', [\App\Http\Controllers\Operations\SandboxCabinetController::class,'transition'])->whereUuid('id')->whereIn('action',['confirm','cancel','simulate'])->middleware('throttle:30,1')->name('sandbox.transition');
    //operations
    Route::get('/operations',[OperationController::class,'index'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('operations');
    Route::get('/currencies',[OperationController::class,'currencies'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('currencies');
    Route::get('my-wallets',[OperationController::class,'myWallets'])->name('my-wallets');
    Route::get('/commission',[OperationController::class,'commission'])->name('commission');
    Route::get('/wallet-balance',[OperationController::class,'walletBalance'])->name('wallet-balance');




    Route::get('/topup-form', static fn () => abort(410, 'Legacy operation disabled'))->name('topup-form');
    Route::post('/top-up-balance', static fn () => abort(410, 'Legacy operation disabled'))->name('top-up-balance');

    Route::get('/wallet/{walletType}/{walletId}/money/send',[SendMoneyController::class,'form'])->name('send-form');
    Route::get('/money/send/{currency}', static fn () => abort(410, 'Legacy operation disabled'))->name('send-money');

    Route::get('check-transactions', static fn () => abort(410, 'Legacy operation disabled'))->name('check-transactions');


    //balance
    Route::get('/all-users-balance',[BalanceController::class,'allUsersBalance'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('all-users-balance');
    Route::get('/all-merchants-balance',[BalanceController::class,'allMerchantsBalance'])->middleware(\App\Http\Middleware\CabinetAdmin::class)->name('all-merchants-balance');
    Route::get('/my-balance',[BalanceController::class,'myBalance'])->name('my-balance');

    /*
|--------------------------------------------------------------------------
| Cold Wallet
|--------------------------------------------------------------------------
*/

    if (config('cold_wallet.registration_enabled') === true) {
        Route::prefix('cold-wallet')
            ->name('cold-wallet.')
            ->group(function () {

                Route::get(
                    '/',
                    [ColdWalletController::class, 'index']
                )->name('index');

                Route::post(
                    '/challenge',
                    [ColdWalletController::class, 'challenge']
                )->middleware('throttle:10,1')
                    ->name('challenge');

                Route::post(
                    '/register',
                    [ColdWalletController::class, 'register']
                )->middleware('throttle:5,1')
                    ->name('register');
            });
    }



});


//Route::get('/mail-test',function (){
//    return view('mailtest');
//});

require __DIR__.'/cold-payment.php';
