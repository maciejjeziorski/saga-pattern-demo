<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('/orders', [OrderController::class, 'index']);
Route::get('/orders/all', [OrderController::class, 'all']);
Route::get('/orders/stats', [OrderController::class, 'statistics']);
Route::post('/orders/create', [OrderController::class, 'store']);
Route::get('/orders/{order}', [OrderController::class, 'show'])->whereUuid('order');
