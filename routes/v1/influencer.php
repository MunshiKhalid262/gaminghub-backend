<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\InfluencerController;

Route::prefix('influencer')->group(function () {
    Route::post('refresh', [AuthController::class, 'refresh']);
});

Route::middleware('auth:sanctum')->group(function () {

    Route::prefix('influencer')->middleware('influencer')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('fetch-profile', [ProfileController::class, 'fetchProfile']);

        // analytics
        Route::get('analytics', [InfluencerController::class, 'analytics']);

        // base URLs for referral link generation (read-only)
        Route::get('referral-share-base-urls', [InfluencerController::class, 'indexReferralShareBaseUrls']);

        // custom referral code: validate, regenerate, update
        Route::get('referral-code/validate', [InfluencerController::class, 'validateReferralCode']);
        Route::post('referral-code/regenerate', [InfluencerController::class, 'regenerateReferralCode']);
        Route::post('referral-code/update', [InfluencerController::class, 'updateReferralCode']);

        Route::get('people', [InfluencerController::class, 'people']);
    });
});
