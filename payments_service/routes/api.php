<?php

use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/payments', [PaymentController::class, 'index']);
Route::get('/payments/stats', [PaymentController::class, 'statistics']);
Route::post('/payments/{payment}/pay', [PaymentController::class, 'pay'])->whereUuid('payment');
