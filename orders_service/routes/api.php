<?php

use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::post('/orders/create', [OrderController::class, 'store']);
Route::get('/orders/{order}', [OrderController::class, 'show'])->whereUuid('order');
