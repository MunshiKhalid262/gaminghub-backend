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

Route::prefix('author')->group(function () {
    // login author
    Route::post('login', [AuthController::class, 'loginAuthor']);
    // google oauth routes
    Route::get('/login/google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('/login/google/callback', [AuthController::class, 'handleGoogleCallback']);

    // verify email
    Route::post('verify-email', [AuthController::class, 'verifyAuthorEmail']);
    // resend email verification
    Route::post('resend-verification', [AuthController::class, 'resendAuthorVerification']);
    // set password
    Route::post('set-password', [AuthController::class, 'setAuthorPassword']);
    // forgot password
    Route::post('forgot-password', [AuthController::class, 'authorForgotPassword']);
    // author profile details for public
    Route::get('/articles-summary', [AuthorDashboardController::class, 'authorProfileSummary']);
});
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('author')->middleware('author')->group(function () {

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

        //! Games CRUD
        Route::prefix('games')->group(function () {
            Route::get('/', [AuthorGameController::class, 'index']);
            Route::post('/', [AuthorGameController::class, 'store']);
            Route::get('/{game}', [AuthorGameController::class, 'show']);
            Route::post('/{game}', [AuthorGameController::class, 'update']);
            // Parameterized routes come after specific routes
            Route::delete('/{game}/translations/{locale}', [AuthorGameController::class, 'deleteTranslationsForLocale']);
            Route::delete('/{game}/translations', [AuthorGameController::class, 'deleteTranslations']);
            Route::delete('/{game}', [AuthorGameController::class, 'destroy']);
            Route::patch('/{game}/{imageId}/set-primary', [AuthorGameController::class, 'setPrimaryImage']);
            Route::post('/{game}/translation', [AuthorGameController::class, 'updateTranslations']);
            Route::post('/import/games', [MainGameController::class, 'import']);
        });

        Route::prefix('tournament-statuses')->group(function () {
            Route::get('/', [TournamentController::class, 'statuses']);
            Route::put('/{id}', [TournamentController::class, 'updateTournamentStatus']); // Update
            Route::put('{id}/translation', [TournamentController::class, 'updateTranslationsForTournamentStatus']); // Translation
        });

        Route::prefix('tournament-categories')->group(function () {
            Route::get('/', [TournamentController::class, 'categories']);
            Route::put('/{id}', [TournamentController::class, 'updateTournamentCategories']); // Update
            Route::put('{id}/translation', [TournamentController::class, 'updateTranslationsForTournamentCategories']); // Translation
        });

        Route::prefix('tournament-reward-types')->group(function () {
            Route::get('/', [TournamentController::class, 'rewardTypes']);
        });

        Route::prefix('tags')->group(function () {
            Route::get('/', [TagController::class, 'index']);
        });

        // Blog CRUD
        Route::prefix('blogs')->group(function () {
            Route::get('/', [BlogController::class, 'index']);
            Route::get('/categories-dropdown', [BlogController::class, 'blogCategoriesDropdown']);
            Route::get('/{blog}', [BlogController::class, 'show']);
            Route::post('/', [BlogController::class, 'store']);
            Route::post('/{blog}', [BlogController::class, 'update']);
            Route::delete('/{blog}', [BlogController::class, 'destroy']);
            Route::put('/{blog}/translation', [BlogController::class, 'updateTranslations']);
        });

        // Dashboard
        Route::get('/dashboard', [AuthorDashboardController::class, 'index']);
        Route::get('/dashboard/top-articles', [AuthorDashboardController::class, 'topArticles']);
    });
});
