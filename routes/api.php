<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\OrderController;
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
});

Route::prefix('orders')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::post('/{order}/confirm', [OrderController::class, 'confirm'])->whereNumber('order');
});
