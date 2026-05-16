<?php

use App\Http\Controllers\API\Admin\BlogController;
use App\Http\Controllers\API\Admin\GameController;
use App\Http\Controllers\API\Author\GameController as AuthorGameController;
use App\Http\Controllers\API\GameController as MainGameController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\Author\AuthorDashboardController;
use App\Http\Controllers\API\GenreController;
use App\Http\Controllers\API\NetworkController;
use App\Http\Controllers\API\PlatformController;
use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\StatusController;
use App\Http\Controllers\API\TagController;
use App\Http\Controllers\API\TournamentController;

Route::prefix('publisher')->group(function () {
    // login publisher
    Route::post('login', [AuthController::class, 'loginPublisher']);
    // google oauth routes
    Route::get('/login/google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('/login/google/callback', [AuthController::class, 'handleGoogleCallback']);
});
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('publisher')->middleware('publisher')->group(function () {

        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::post('change-password', [AuthController::class, 'changePassword']);
        Route::get('fetch-profile', [ProfileController::class, 'fetchProfile']);
        Route::post('update-profile', [ProfileController::class, 'updateProfile']);

        Route::prefix('statuses')->group(function () {
            Route::get('/', [StatusController::class, 'index']);  // Fetch all statuses
        });

        Route::prefix('genres')->group(function () {
            Route::get('/', [GenreController::class, 'index']);  // Fetch all genres
        });

        Route::prefix('networks')->group(function () {
            Route::get('/', [NetworkController::class, 'index']);  // Fetch all networks
        });

        Route::prefix('platforms')->group(function () {
            Route::get('/', [PlatformController::class, 'index']);  // Fetch all platforms
        });

        Route::prefix('tags')->group(function () {
            Route::get('/', [TagController::class, 'index']);
        });

        // Blog CRUD
        Route::prefix('blogs')->group(function () {
            Route::get('/', [BlogController::class, 'index']);
            Route::get('/categories-dropdown', [BlogController::class, 'blogCategoriesDropdown']);
            Route::get('/{blog}', [BlogController::class, 'show']);
            Route::post('/{id}/review', [BlogController::class, 'review']);
        });
    });
});
