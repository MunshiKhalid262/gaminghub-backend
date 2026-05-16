<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;

Route::prefix('admin')->group(function () {
    Route::post('login', [AuthController::class, 'loginAdmin']);
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::post('verify-email', [AuthController::class, 'verifyEmail']);
    Route::post('forgot-password', [AuthController::class, 'authorForgotPassword']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
});
