<?php

use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CheckInController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\MpesaWebhookController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PayoutController;
use Illuminate\Support\Facades\Route;

Route::get('/user', [AuthController::class, 'me'])->middleware('auth:sanctum');

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

// Payment provider callbacks — no auth, idempotent by checkout_request_id
Route::post('/webhooks/mpesa', MpesaWebhookController::class)->name('webhooks.mpesa');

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
        Route::get('/reports/trial-balance/by-currency', [AccountingController::class, 'trialBalanceByCurrency'])->whereNumber('event');
        Route::get('/reports/income-statement', [AccountingController::class, 'incomeStatement'])->whereNumber('event');
        Route::get('/reports/income-statement/by-currency', [AccountingController::class, 'incomeStatementByCurrency'])->whereNumber('event');
        Route::get('/statement', [AccountingController::class, 'statement'])->whereNumber('event');
        Route::post('/expenses', [AccountingController::class, 'storeExpense'])->whereNumber('event');
        Route::get('/payouts', [PayoutController::class, 'index'])->whereNumber('event');
        Route::post('/payouts', [PayoutController::class, 'store'])->whereNumber('event');

        // Gate check-in, wristbands & attendance — host owner or admin
        Route::post('/checkin', [CheckInController::class, 'scanTicket'])->whereNumber('event');
        Route::post('/checkin/band', [CheckInController::class, 'scanBand'])->whereNumber('event');
        Route::post('/bands/generate', [CheckInController::class, 'generateBands'])->whereNumber('event');
        Route::get('/bands', [CheckInController::class, 'bands'])->whereNumber('event');
        Route::post('/bands/{band}/deactivate', [CheckInController::class, 'deactivateBand'])->whereNumber('event')->whereNumber('band');
        Route::post('/tickets/band', [CheckInController::class, 'bindBand'])->whereNumber('event');
        Route::get('/tickets/{order}/list', [CheckInController::class, 'orderTickets'])->whereNumber('event')->whereNumber('order');
        Route::get('/attendance', [CheckInController::class, 'attendance'])->whereNumber('event');
        Route::get('/attendees', [CheckInController::class, 'attendees'])->whereNumber('event');
        Route::get('/checkins', [CheckInController::class, 'checkIns'])->whereNumber('event');
    });
});

Route::prefix('payouts')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [PayoutController::class, 'adminIndex']);
    Route::post('/{payout}/pay', [PayoutController::class, 'pay'])->whereNumber('payout');
    Route::post('/{payout}/settle', [PayoutController::class, 'settle'])->whereNumber('payout');
    Route::post('/{payout}/reject', [PayoutController::class, 'reject'])->whereNumber('payout');
});

Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
    Route::get('/reports/trial-balance', [AccountingController::class, 'platformTrialBalance']);
    Route::get('/reports/trial-balance/by-currency', [AccountingController::class, 'platformTrialBalanceByCurrency']);
    Route::get('/reports/trial-balance.csv', [AccountingController::class, 'platformTrialBalanceCsv']);
    Route::get('/reports/income-statement', [AccountingController::class, 'platformIncomeStatement']);
    Route::get('/reports/income-statement/by-currency', [AccountingController::class, 'platformIncomeStatementByCurrency']);
    Route::get('/reports/aged-payables', [AccountingController::class, 'agedPayables']);
    Route::post('/journal-entries', [AccountingController::class, 'storeJournalEntry']);
    Route::post('/journal-entries/{journalEntry}/reverse', [AccountingController::class, 'reverseJournalEntry'])->whereNumber('journalEntry');
    Route::get('/settings', [AccountingController::class, 'settings']);
    Route::put('/settings', [AccountingController::class, 'updateSettings']);
});

Route::prefix('orders')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::post('/{order}/confirm', [OrderController::class, 'confirm'])->whereNumber('order');
    Route::post('/{order}/refund', [OrderController::class, 'refund'])->whereNumber('order');
    Route::post('/{order}/chargeback', [OrderController::class, 'chargeback'])->whereNumber('order');
    Route::get('/{order}/receipt', [OrderController::class, 'receipt'])->whereNumber('order');
    Route::get('/{order}/credit-note', [OrderController::class, 'creditNote'])->whereNumber('order');
});
