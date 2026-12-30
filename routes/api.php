<?php

use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PayoutController;
use Illuminate\Support\Facades\Route;

Route::get('/user', [AuthController::class, 'me'])->middleware('auth:sanctum');

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

Route::prefix('events')->group(function () {
    Route::get('/', [EventController::class, 'index']);
    Route::get('/mine', [EventController::class, 'mine'])->middleware('auth:sanctum');
    Route::post('/', [EventController::class, 'store'])->middleware('auth:sanctum');
    Route::get('/{event}', [EventController::class, 'show'])->whereNumber('event');
    Route::put('/{event}', [EventController::class, 'update'])->middleware('auth:sanctum')->whereNumber('event');
    Route::delete('/{event}', [EventController::class, 'destroy'])->middleware('auth:sanctum')->whereNumber('event');

    // Event accounting — host owner or admin (enforced per-action)
    Route::middleware('auth:sanctum')->prefix('{event}')->group(function () {
        Route::get('/accounts', [AccountingController::class, 'index'])->whereNumber('event');
        Route::get('/ledger', [AccountingController::class, 'ledger'])->whereNumber('event');
        Route::get('/reports/trial-balance', [AccountingController::class, 'trialBalance'])->whereNumber('event');
        Route::get('/reports/income-statement', [AccountingController::class, 'incomeStatement'])->whereNumber('event');
        Route::get('/statement', [AccountingController::class, 'statement'])->whereNumber('event');
        Route::post('/expenses', [AccountingController::class, 'storeExpense'])->whereNumber('event');
        Route::get('/payouts', [PayoutController::class, 'index'])->whereNumber('event');
        Route::post('/payouts', [PayoutController::class, 'store'])->whereNumber('event');
    });
});

Route::prefix('payouts')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [PayoutController::class, 'adminIndex']);
    Route::post('/{payout}/pay', [PayoutController::class, 'pay'])->whereNumber('payout');
    Route::post('/{payout}/reject', [PayoutController::class, 'reject'])->whereNumber('payout');
});

Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
    Route::get('/reports/trial-balance', [AccountingController::class, 'platformTrialBalance']);
    Route::get('/reports/income-statement', [AccountingController::class, 'platformIncomeStatement']);
    Route::post('/journal-entries', [AccountingController::class, 'storeJournalEntry']);
});

Route::prefix('orders')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::post('/{order}/confirm', [OrderController::class, 'confirm'])->whereNumber('order');
    Route::post('/{order}/refund', [OrderController::class, 'refund'])->whereNumber('order');
    Route::get('/{order}/receipt', [OrderController::class, 'receipt'])->whereNumber('order');
});
