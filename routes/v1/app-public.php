<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\{
    AuthController,
    ProfileController,
    GameController,
    TournamentController,
    StatusController,
    GenreController,
    FeaturedCategoryController,
    NetworkController,
    PlatformController,
    TagController,
    SocialLinkController,
    QuestController as UserQuestController,
    LeaderboardController,
    ContentCreatorController,
    LiveStreamController,
    TeamsController,
    BlogController as UserBlogController,
    AdResolveController,
    AwardPublicController,
    AwardWinnerHistoryController,
    BlogCategoryController,
    FeedbackController,
    SearchController,
    SuperAdAnalyticsController,
    SuperAdController,
    TwitchWebhookController
};
use App\Http\Controllers\API\Forum\{
    ForumTopicController,
    ForumCommentController
};
use App\Http\Controllers\API\Admin\ReferralController;
use App\Http\Controllers\API\NewsletterController;
use App\Http\Controllers\API\Podcast\PodcastCategoryController;
use App\Http\Controllers\API\Podcast\PodcastController;
use App\Http\Controllers\API\Podcast\PodcastEngagementController;

Route::prefix('app')->group(function () {

    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'loginUser']);
    //! Guest login
    Route::post('guest-login', [AuthController::class, 'guestLogin']);
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::post('verify-email', [AuthController::class, 'verifyEmail']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
    //! Referral: validate code & record click (no auth; checks ReferralCode table only)
    Route::post('referral/click', [ReferralController::class, 'recordClick']);
    //! Newsletter: subscribe / unsubscribe (no auth)
    Route::prefix('newsletter')->group(function () {
        Route::post('subscribe', [NewsletterController::class, 'subscribe']);
        Route::post('unsubscribe', [NewsletterController::class, 'unsubscribe']);
        Route::get('unsubscribe', [NewsletterController::class, 'unsubscribeByLink'])
            ->name('newsletter.unsubscribe')
            ->middleware('signed');
    });
    // ! Tags API......
    Route::prefix('tags')->group(function () {
        Route::get('/', [TagController::class, 'index']);
    });

    //! social callback
    Route::get('/social/callback/{provider}', [SocialLinkController::class, 'handleCallback'])
        ->where('provider', 'twitter|discord|twitch|telegram');

    //! Display Content-Item
    Route::get('/content-items/{id}', [ContentCreatorController::class, 'display']);
    //! google login
    Route::get('/login/google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('/login/google/callback', [AuthController::class, 'handleGoogleCallback']);
    //! Games API
    Route::prefix('games')->group(function () {
        Route::get('/', [GameController::class, 'index']);
        Route::get('/{game}', [GameController::class, 'show']);
        Route::post('/register-new-game', [GameController::class, 'registerNewGame']);
        Route::get('/{game}/related-posts', [ContentCreatorController::class, 'relatedPosts']);

        // Public reviews API
        Route::get('/{game}/reviews', [GameController::class, 'reviews']);
        Route::post('/{game}/reviews', [GameController::class, 'storeReview']);
    });

    //! Teams API ......
    Route::prefix('teams')->group(function () {
        //! Fresh Api's ......
        Route::get('all-teams', [TeamsController::class, 'getFollowedTeams']);  // Get paginated list of all teams excluding user's managed or member teams
        Route::get('/find/{identifier}', [TeamsController::class, 'showByIdOrSlug']); // Get a team by ID or slug (public)
        Route::get('stats', [TeamsController::class, 'getTeamsStats']);  // Get teams statistics (total teams, admin verified teams, total members)
        Route::get('/games-lite', [TeamsController::class, 'getGamesLite']); // Filters api: Get all games (id, name, translations) excluding admin-only statuses
        Route::get('check-follow-join-status', [TeamsController::class, 'checkTeamFollowAndJoinStatus']); // Check if user follows team and if join request sent (requires team_id as UUID or slug and user_id query params)
        Route::get('leaderboard', [TeamsController::class, 'getTeamsLeaderboard']); // Get teams leaderboard (paginated, top 50 teams ranked by points)
        Route::get('/team-info/{identifier}', [TeamsController::class, 'getTeamInfo']); // Get team info by team_id or slug (path param) - returns rank, total players, main game, victories, founding date, total points
        Route::get('/{identifier}/tournaments', [TeamsController::class, 'getTeamTournaments']); // Get tournaments owned by a team (team_id or slug as path param)
        Route::get('/{identifier}/upcoming-tournaments', [TeamsController::class, 'getTeamUpcomingTournaments']); // Get upcoming tournaments for a team (team_id or slug as path param) - from TeamsTournamentRegistration
        Route::get('/tournaments/list', [TeamsController::class, 'getAvailableTournaments']); // Get paginated list of tournaments for team registration (public, supports page, per_page, search query params)
        // ! Fresh Api's End ......
    });

    //! Tournaments API ......
    Route::prefix('tournaments')->group(function () {
        Route::get('/', [TournamentController::class, 'index']);
        Route::get('/solo', [TournamentController::class, 'indexSolo']); // Only solo tournaments (is_for_teams = false or null, supports date query param: date=2026-01-23 to filter by start_date)
        Route::get('/teams/created', [TournamentController::class, 'getCreatedTournamentsForTeams']); // Get created tournaments for teams (is_for_teams = true, same response format as tournaments index, supports date query param: date=2026-01-23 to filter by start_date)
        Route::get('/by-date', [TournamentController::class, 'getTournamentsByDate']); // Get tournaments date-wise with status for a year (supports year and tournament_type/type query params: tournament_type=solo or type=solo for solo tournaments, tournament_type=team or type=team for team tournaments)
        Route::get('/solo/{tournament}/leaderboard', [TournamentController::class, 'soloLeaderboard']); // Get solo tournament leaderboard by score (rank by points desc, same rank then name alphabetically)
        Route::get('/teams/{tournament}/leaderboard', [TournamentController::class, 'teamsLeaderboard']); // Get teams tournament leaderboard by score (rank by points desc, same rank then name alphabetically)
        Route::get('/solo/{tournament}', [TournamentController::class, 'showSoloDetails']); // Get solo tournament details with player count
        Route::get('/teams/{tournament}', [TournamentController::class, 'showTeamsDetails']); // Get teams tournament details with teams count
        Route::get('/stats/{identifier}', [TournamentController::class, 'tournamentStats']); // Get tournament stats by ID or alias (joined count, entry fee, reward type, dates, prize, etc.)
        Route::get('/upcoming', [TournamentController::class, 'upcoming']); // Up to 10 upcoming per segment. ?type=solo|teams for that type only; omit for mixed (solo + teams).
        Route::get('/related', [TournamentController::class, 'relatedTournaments']); // Get related tournaments by category and tags. Query params: tournament (id/alias), type (solo/teams/team), per_page, page. Returns paginated list.
        Route::get('/solo/{tournament_id}/participants', [TournamentController::class, 'getSoloTournamentParticipants']); // Get paginated list of users registered for a solo tournament (public)
        Route::get('/{tournament}', [TournamentController::class, 'show']);
        Route::get('/teams/{tournament}/participants', [TournamentController::class, 'teamsParticipants']); // Get team participants (managers + members) for a teams tournament
    });

    Route::get('/tournament-statuses', [TournamentController::class, 'statuses']);
    Route::get('/tournament-categories', [TournamentController::class, 'categories']);


    Route::prefix('content-items')->group(function () {
        Route::get('/', [ContentCreatorController::class, 'index']);
        Route::get('/live/streams', [LiveStreamController::class, 'streams']);
        Route::get('/{user_id}/items', [ContentCreatorController::class, 'listByUserId']);
    });

    //! Quests API
    Route::prefix('quests')->group(function () {
        Route::get('/', [UserQuestController::class, 'index']);
    });
    // Statuses API
    Route::prefix('statuses')->group(function () {
        Route::get('/', [StatusController::class, 'index']);  // Fetch
    });
    // Genres API
    Route::prefix('genres')->group(function () {
        Route::get('/', [GenreController::class, 'index']);  // Fetch
    });

    // Featured categories API (Best of VR: Top Games, Top Experiences, Editor's Picks)
    Route::prefix('featured-categories')->group(function () {
        Route::get('/', [FeaturedCategoryController::class, 'index']);
    });

    // Networks API
    Route::prefix('networks')->group(function () {
        Route::get('/', [NetworkController::class, 'index']);  // Fetch
    });

    // Platforms API
    Route::prefix('platforms')->group(function () {
        Route::get('/', [PlatformController::class, 'index']);  // Fetch
    });



    // Leaderboard
    Route::get('leaderboard', [LeaderboardController::class, 'index']);

    Route::prefix('league')->group(function () {
        // league leaderboard
        Route::get('/weekly/leaderboard', [LeaderboardController::class, 'leaderboard']);
    });
    // Route::get('league/weekly/leaderboard', [LeaderboardController::class, 'weeklyLeaderboard']);

    // twitch webhooks
    Route::post('/twitch/webhooks/callback/{event}', [TwitchWebhookController::class, 'handle'])->name('twitch.webhook.callback');

    // fetch profile
    Route::get('fetch-profile', [ProfileController::class, 'fetchProfile']);

    //! Blog's routes
    Route::prefix('blogs')->group(function () {
        Route::get('/', [UserBlogController::class, 'index']);
        Route::get('/{blog}', [UserBlogController::class, 'show']);
        // related blogs
        Route::get('/{blog}/related', [UserBlogController::class, 'relatedBlogs']);
        Route::middleware(['throttle:60,1'])->group(function () {
            Route::get('/ads/resolve', [AdResolveController::class, 'resolve']);
        });
        Route::post('/ads/{ad}/click', [AdResolveController::class, 'clickOnAd']);
        Route::get('/featured/list', [UserBlogController::class, 'featuredList']);
        Route::get('/categories/list', [BlogCategoryController::class, 'index']);
    });

    // community forum routes
    Route::prefix('forum')->group(function () {
        Route::get('/topics', [ForumTopicController::class, 'index']);
        Route::get('/topics/{id}', [ForumTopicController::class, 'show']);
        Route::get('/topics/{id}/comments', [ForumCommentController::class, 'index']);
        Route::middleware(['throttle:60,1'])->group(function () {
            Route::get('/ads/resolve', [AdResolveController::class, 'resolveNextBannerForTopic']);
        });
        Route::post('/ads/{ad}/click', [AdResolveController::class, 'clickOnForumAd']);
        // related topics
        Route::get('/topics/{id}/related', [ForumTopicController::class, 'relatedTopics']);
        Route::get('/my/topics', [ForumTopicController::class, 'myTopics']);
    });

    // Super Ads
    Route::prefix('super-ads')->group(function () {
        Route::get('/', [SuperAdController::class, 'index']);
        // ad click
        Route::post('/{ad}/click', [SuperAdAnalyticsController::class, 'clickOnSuperAd']);
        // ad impression
        Route::post('/{ad}/impression', [SuperAdAnalyticsController::class, 'logImpression']);
    });

    Route::post('/feedback', [FeedbackController::class, 'store']);
    // Categories (read-only for public)
    Route::prefix('podcast-categories')->group(function () {
        Route::get('',           [PodcastCategoryController::class, 'index']);
        Route::get('{category}', [PodcastCategoryController::class, 'show']);
    });

    // Podcasts (published only)
    Route::prefix('podcasts')->group(function () {
        Route::get('', [PodcastController::class, 'index']);
        Route::get('{podcastId}', [PodcastController::class, 'show']);
        // List comments — publicly accessible
        Route::get('{podcastId}/comments', [PodcastEngagementController::class, 'listComments'])->whereUuid('podcastId');

        // Share link — publicly accessible
        Route::get('{podcastId}/share', [PodcastEngagementController::class, 'share'])->whereUuid('podcastId');

        // related podcasts
        Route::get('/{podcastId}/related', [PodcastController::class, 'relatedPodcasts'])->whereUuid('podcastId');
    });

    // Awards
    Route::prefix('awards')->group(function () {
        Route::get('/categories', [AwardPublicController::class, 'getActiveCategories']);
        Route::get('/categories/{categoryId}/nominees', [AwardPublicController::class, 'getCategoryNominees'])->whereUuid('categoryId');
        Route::post('/categories/{categoryId}/vote', [AwardPublicController::class, 'castVote'])->whereUuid('categoryId');
        Route::get('/winner-history', [AwardWinnerHistoryController::class, 'index']);
    });

    // Search & Suggestions
    Route::get('/search', [SearchController::class, 'search']);
    Route::get('/suggest', [SearchController::class, 'suggest']);
});
