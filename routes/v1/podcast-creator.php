<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\Podcast\PodcastCategoryController;
use App\Http\Controllers\API\Podcast\PodcastController;
use App\Http\Controllers\API\Podcast\PodcastCreatorDashboardController;
use App\Http\Controllers\API\ProfileController;

Route::prefix('podcast-creator')->group(function () {
    // login author
    Route::post('login', [AuthController::class, 'loginPodcastCreator']);
    Route::get('/login/google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('/login/google/callback', [AuthController::class, 'handleGoogleCallback']);
});
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('podcast-creator')->middleware('podcast-creator')->group(function () {

        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::post('change-password', [AuthController::class, 'changePassword']);
        Route::get('fetch-profile', [ProfileController::class, 'fetchProfile']);
        Route::post('update-profile', [ProfileController::class, 'updateProfile']);

        Route::get('dashboard',     [PodcastCreatorDashboardController::class, 'index']);

        Route::prefix('podcasts')->group(function () {
            Route::post('/',              [PodcastController::class, 'store']);
            Route::put('{podcast}',     [PodcastController::class, 'update']);
            Route::delete('{podcast}',  [PodcastController::class, 'destroy']);
            Route::get('/',            [PodcastController::class, 'myPodcasts']);
            Route::get('{podcast}',     [PodcastController::class, 'show']);
            Route::post('/{id}/translation', [PodcastController::class, 'updateTranslations']);
        });
        Route::prefix('podcast-categories')->group(function () {
            Route::get('',           [PodcastCategoryController::class, 'index']);
            Route::get('{category}', [PodcastCategoryController::class, 'show']);
        });
    });
});
