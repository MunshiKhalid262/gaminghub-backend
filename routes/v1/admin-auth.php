<?php

use App\Http\Controllers\API\Admin\AchievementController;
use App\Http\Controllers\API\Admin\AdController;
use App\Http\Controllers\API\Admin\AdminContentController;
use App\Http\Controllers\API\Admin\AdsReportController;
use App\Http\Controllers\API\Admin\AuthorController;
use App\Http\Controllers\API\Admin\AwardAdminController;
use App\Http\Controllers\API\Admin\BadgeController;
use App\Http\Controllers\API\Admin\CreatorRequestController as AdminCreatorRequestController;
use App\Http\Controllers\API\Admin\ForumController;
use App\Http\Controllers\API\Admin\FeaturedCategoryController as AdminFeaturedCategoryController;
use App\Http\Controllers\API\Admin\GameController;
use App\Http\Controllers\API\GameController as MainGameController;
use App\Http\Controllers\API\Admin\LeagueController;
use App\Http\Controllers\API\Admin\GameReviewController;
use App\Http\Controllers\API\Admin\QuestController;
use App\Http\Controllers\API\Admin\ReferralController;
use App\Http\Controllers\API\Admin\SuperAdsReportController;
use App\Http\Controllers\API\Admin\TeamsController;
use App\Http\Controllers\API\Admin\UserController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\Admin\BlogController;
use App\Http\Controllers\API\Admin\BlogCategoryController;
use App\Http\Controllers\API\ContentCreatorController;
use App\Http\Controllers\API\EmailTemplateController;
use App\Http\Controllers\API\GenreController;
use App\Http\Controllers\API\NetworkController;
use App\Http\Controllers\API\PlatformController;
use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\StatusController;
use App\Http\Controllers\API\TagController;
use App\Http\Controllers\API\Admin\AdminTournamentController;
use App\Http\Controllers\API\Admin\LeagueSeasonController;
use App\Http\Controllers\API\Admin\LevelController;
use App\Http\Controllers\API\Admin\RoleRequestController;
use App\Http\Controllers\API\AwardPublicController;
use App\Http\Controllers\API\AwardWinnerHistoryController;
use App\Http\Controllers\API\NewsletterController;
use App\Http\Controllers\API\Podcast\PodcastApprovalController;
use App\Http\Controllers\API\Podcast\PodcastCategoryController;
use App\Http\Controllers\API\Podcast\PodcastController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {

    Route::prefix('admin')->middleware('admin')->group(function () {

        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::post('change-password', [AuthController::class, 'changePassword']);
        Route::get('fetch-profile', [ProfileController::class, 'fetchProfile']);
        Route::post('update-profile', [ProfileController::class, 'updateProfile']);

        //! Users CRUD
        Route::prefix('users')->group(function () {
            Route::get('/', [UserController::class, 'index']);
            Route::post('/', [UserController::class, 'store']);
            Route::get('{id}', [UserController::class, 'show']);
            Route::put('{id}', [UserController::class, 'update']);
            Route::delete('{id}', [UserController::class, 'destroy']);
            Route::patch('{id}/toggle-status', [UserController::class, 'toggleStatus']);
            Route::patch('{id}/toggle-verify', [UserController::class, 'toggleVerify']);
            Route::patch('{id}/toggle-author', [UserController::class, 'toggleAuthor']);
            Route::patch('{id}/toggle-creator', [UserController::class, 'toggleCreator']);
            Route::patch('{id}/toggle-podcast-creator', [UserController::class, 'togglePodcastCreator']);
            Route::patch('{id}/toggle-publisher', [UserController::class, 'togglePublisher']);
            // author list for dropdown
            Route::get('authors/dropdown', [UserController::class, 'authorList']);
            // bulk update users (for toggling author, creator, publisher roles)
            Route::post('/bulk/update', [UserController::class, 'bulkUpdateUsers']);
            // bulk delete users
            Route::delete('/bulk/delete', [UserController::class, 'bulkDeleteUsers']);
        });

        //! Statuses CRUD
        Route::prefix('statuses')->group(function () {
            Route::get('/', [StatusController::class, 'index']);  // Fetch
            Route::post('/', [StatusController::class, 'store']); // Add
            Route::put('/{status}', [StatusController::class, 'update']); // Update
            Route::put('{status}/translation', [StatusController::class, 'updateTranslations']); // Translation
            Route::delete('/{status}', [StatusController::class, 'destroy']); // Delete
        });

        //! Genres CRUD
        Route::prefix('genres')->group(function () {
            Route::get('/', [GenreController::class, 'index']);  // Fetch
            Route::post('/', [GenreController::class, 'store']); // Add
            Route::put('/{genre}', [GenreController::class, 'update']); // Update
            Route::put('{genre}/translation', [GenreController::class, 'updateTranslations']); // Translation
            Route::delete('/{genre}', [GenreController::class, 'destroy']); // Delete
        });

        //! Featured Categories CRUD (Best of VR: Top Games, Top Experiences, Editor's Picks)
        Route::prefix('featured-categories')->group(function () {
            Route::get('/', [AdminFeaturedCategoryController::class, 'index']);
            Route::post('/', [AdminFeaturedCategoryController::class, 'store']);
            Route::get('{id}', [AdminFeaturedCategoryController::class, 'show'])->whereUuid('id');
            Route::put('{id}', [AdminFeaturedCategoryController::class, 'update'])->whereUuid('id');
            Route::put('{id}/translation', [AdminFeaturedCategoryController::class, 'updateTranslations'])->whereUuid('id');
            Route::delete('{id}', [AdminFeaturedCategoryController::class, 'destroy'])->whereUuid('id');
        });

        //! Networks CRUD
        Route::prefix('networks')->group(function () {
            Route::get('/', [NetworkController::class, 'index']);  // Fetch
            Route::post('/', [NetworkController::class, 'store']); // Add
            Route::put('/{network}', [NetworkController::class, 'update']); // Update
            Route::put('{network}/translation', [NetworkController::class, 'updateTranslations']); // Translation
            Route::delete('/{network}', [NetworkController::class, 'destroy']); // Delete
        });

        //! Platforms CRUD
        Route::prefix('platforms')->group(function () {
            Route::get('/', [PlatformController::class, 'index']);  // Fetch
            Route::post('/', [PlatformController::class, 'store']); // Add
            Route::put('/{platform}', [PlatformController::class, 'update']); // Update
            Route::put('{platform}/translation', [PlatformController::class, 'updateTranslations']); // Translation
            Route::delete('/{platform}', [PlatformController::class, 'destroy']); // Delete
        });

        //! Teams CRUD
        Route::prefix('teams')->group(function () {
            // ! New Set of Api ......
            Route::get('/', [TeamsController::class, 'index']);  // Fetch
            Route::post('/{id}/toggle-verification', [TeamsController::class, 'toggleVerification']);  // Toggle verification
            Route::post('/{id}/toggle-active', [TeamsController::class, 'toggleActive']);  // Toggle active status
            Route::get('/{id}', [TeamsController::class, 'show'])->whereUuid('id');  // Team details by ID
            Route::get('/{id}/join-requests', [TeamsController::class, 'teamJoinRequests'])->whereUuid('id');  // Team join requests
            Route::post('/join-requests/approve', [TeamsController::class, 'adminApproveJoinRequests']);  // Admin approve join requests
            Route::get('/{id}/make-manager', [TeamsController::class, 'getApprovedMembersForManager'])->whereUuid('id');  // List approved members
            Route::post('/{id}/make-manager', [TeamsController::class, 'makeManager'])->whereUuid('id');  // Assign manager
            Route::post('/{id}/remove-manager', [TeamsController::class, 'removeManager'])->whereUuid('id');  // Remove manager
            Route::get('/{id}/view-members', [TeamsController::class, 'viewMembers'])->whereUuid('id');  // Approved members
            Route::get('/{id}/view-managers', [TeamsController::class, 'viewManagers'])->whereUuid('id');  // Managers list
            Route::get('/{id}/add-member', [TeamsController::class, 'getUsersForAddMember'])->whereUuid('id');  // List users for adding as member
            Route::post('/{id}/add-member', [TeamsController::class, 'addMember'])->whereUuid('id');  // Add user as team member
            Route::post('/{id}/remove-member', [TeamsController::class, 'removeMember'])->whereUuid('id');  // Remove member from team
            Route::get('/skill-levels', [TeamsController::class, 'skillLevelsList']); // List all skill levels
            Route::get('/play-styles', [TeamsController::class, 'playStylesList']); // List all play styles
            Route::post('/{id}', [TeamsController::class, 'update'])->whereUuid('id');  // Update team details
            Route::get('/{id}/preferences', [TeamsController::class, 'getTeamPreferences'])->whereUuid('id');  // Get team skill levels and play styles
            Route::post('/{id}/block-user', [TeamsController::class, 'blockUser'])->whereUuid('id');  // Block user from team
            Route::post('/{id}/unblock-user', [TeamsController::class, 'unblockUser'])->whereUuid('id');  // Unblock user from team
            Route::get('/{id}/blocked-users', [TeamsController::class, 'viewBlockedUsers'])->whereUuid('id');  // List blocked users for team
            // ! End of New Set of Api ......


            //! Team Managers CRUD
            Route::prefix('managers')->group(function () {
                Route::get('/', [TeamsController::class, 'teamManagersIndex']);  // List all
                Route::post('/{id}/toggle-active', [TeamsController::class, 'toggleManagerActive']);  // Toggle active status
                Route::post('/change', [TeamsController::class, 'changeManager']);  // Change manager for a team
            });

            //! Team Members
            Route::get('/members', [TeamsController::class, 'teamMembersIndex']); // List members for a team

            //! SkillLevel CRUD
            Route::prefix('skill-levels')->group(function () {
                // Route::get('/', ...) removed - using route at line 380 instead
                Route::get('/{id}', [TeamsController::class, 'skillLevelsShow']);  // Get one
                Route::post('/', [TeamsController::class, 'skillLevelsStore']);  // Create
                Route::post('/{id}/update', [TeamsController::class, 'skillLevelsUpdate']);  // Update
                Route::post('/{id}/delete', [TeamsController::class, 'skillLevelsDestroy']);  // Delete
            });

            //! PlayStyle CRUD
            Route::prefix('play-styles')->group(function () {
                // Route::get('/', ...) removed - using route at line 381 instead
                Route::get('/{id}', [TeamsController::class, 'playStylesShow']);  // Get one
                Route::post('/', [TeamsController::class, 'playStylesStore']);  // Create
                Route::post('/{id}/update', [TeamsController::class, 'playStylesUpdate']);  // Update
                Route::post('/{id}/delete', [TeamsController::class, 'playStylesDestroy']);  // Delete
            });
        });

        //! Games CRUD
        Route::prefix('games')->group(function () {
            Route::get('/', [GameController::class, 'index']);
            Route::post('/', [MainGameController::class, 'store']);

            // Specific routes must come before parameterized routes to avoid conflicts
            Route::post('/import/games', [MainGameController::class, 'import']);
            Route::get('/user/created', [MainGameController::class, 'getUserCreatedGames']);
            Route::match(['get', 'post'], '/user/status-management', [MainGameController::class, 'gameStatusManagement']);

            // User game reviews moderation
            Route::prefix('user-reviews')->group(function () {
                Route::get('/', [GameReviewController::class, 'index']);
                Route::post('/{id}/approve', [GameReviewController::class, 'approve'])->whereUuid('id');
                Route::post('/{id}/reject', [GameReviewController::class, 'reject'])->whereUuid('id');
            });

            // Featured categories (non-parameter route)
            Route::get('/featured-categories', [MainGameController::class, 'featuredCategories']);

            // Parameterized routes come after specific routes
            Route::get('/{game}', [MainGameController::class, 'show'])->whereUuid('game');
            Route::post('/{game}', [MainGameController::class, 'update'])->whereUuid('game');
            Route::post('/{game}/featured-categories', [MainGameController::class, 'syncFeaturedCategories'])->whereUuid('game');
            Route::delete('/{game}/translations/{locale}', [MainGameController::class, 'deleteTranslationsForLocale'])->whereUuid('game');
            Route::delete('/{game}/translations', [MainGameController::class, 'deleteTranslations'])->whereUuid('game');
            Route::delete('/{game}', [MainGameController::class, 'destroy'])->whereUuid('game');
            Route::patch('/{game}/{imageId}/set-primary', [MainGameController::class, 'setPrimaryImage'])->whereUuid('game');
            Route::patch('/{game}/toggle-live', [MainGameController::class, 'toggleLive'])->whereUuid('game');
            Route::post('/{game}/translation', [MainGameController::class, 'updateTranslations'])->whereUuid('game');
        });
        //! Email Templates CRUD
        Route::prefix('templates')->group(function () {
            Route::get('/', [EmailTemplateController::class, 'index']);
            Route::put('/{id}', [EmailTemplateController::class, 'update']);
            Route::post('/{id}/send-test', [EmailTemplateController::class, 'sendTest']);
        });

        //! Tournaments CRUD
        Route::prefix('tournaments')->group(function () {
            Route::get('/', [AdminTournamentController::class, 'index']); // All tournaments (team + solo)
            Route::get('/solo', [AdminTournamentController::class, 'indexSolo']); // Only solo tournaments
            Route::get('/{tournament}', [AdminTournamentController::class, 'show']);
            Route::post('/', [AdminTournamentController::class, 'store']);
            Route::post('/{tournament}', [AdminTournamentController::class, 'update']);
            Route::delete('/{tournament}', [AdminTournamentController::class, 'destroy']);
            Route::delete('/{tournament}/translations/{locale}', [AdminTournamentController::class, 'deleteTranslationsForLocale']);
            Route::patch('/{tournament}/{imageId}/set-primary', [AdminTournamentController::class, 'setPrimaryImage']);
            Route::patch('/{tournament}/toggle-status', [AdminTournamentController::class, 'toggleStatus']);
            Route::post('/{tournament}/translation', [AdminTournamentController::class, 'updateTranslations']);
            Route::post('/import/tournaments', [AdminTournamentController::class, 'import']);
            Route::put('/{id}/toggle-featured', [AdminTournamentController::class, 'toggleFeatured']);
            Route::put('/{id}/toggle-for-teams', [AdminTournamentController::class, 'toggleForTeams']); // Toggle is_for_teams flag for tournament
        });
        Route::prefix('tournament-statuses')->group(function () {
            Route::get('/', [AdminTournamentController::class, 'statuses']);
            Route::put('/{id}', [AdminTournamentController::class, 'updateTournamentStatus']); // Update
            Route::put('{id}/translation', [AdminTournamentController::class, 'updateTranslationsForTournamentStatus']); // Translation
        });

        Route::prefix('tournament-categories')->group(function () {
            Route::get('/', [AdminTournamentController::class, 'categories']);
            Route::put('/{id}', [AdminTournamentController::class, 'updateTournamentCategories']); // Update
            Route::put('{id}/translation', [AdminTournamentController::class, 'updateTranslationsForTournamentCategories']); // Translation
        });

        Route::prefix('tournament-reward-types')->group(function () {
            Route::get('/', [AdminTournamentController::class, 'rewardTypes']);
        });

        Route::prefix('tags')->group(function () {
            Route::get('/', [TagController::class, 'index']);
        });

        //! Quests CRUD
        Route::prefix('quests')->group(function () {
            Route::get('/config', [QuestController::class, 'getConfig']);
            Route::get('/pending-approvals', [QuestController::class, 'approvalList']);
            Route::get('/', [QuestController::class, 'index']);
            Route::post('/', [QuestController::class, 'store']);
            Route::put('/{quest}', [QuestController::class, 'update']);
            Route::get('/{quest}', [QuestController::class, 'show']);
            Route::delete('/{quest}', [QuestController::class, 'destroy']);
            Route::post('/{quest}/update-approval-status', [QuestController::class, 'updateStatus']);
            Route::put('{quest}/translation', [QuestController::class, 'updateTranslations']); // Translation
            Route::delete('/{quest}/translations/{locale}', [QuestController::class, 'deleteTranslationsForLocale']);
        });

        Route::prefix('content-items')->group(function () {
            Route::get('/', [AdminContentController::class, 'index']);
            Route::patch('/{id}/toggle-status', [AdminContentController::class, 'toggleStatus'])
                ->whereUuid('id');
            Route::delete('/{content}', [ContentCreatorController::class, 'destroy']);
            Route::get('/{id}', [ContentCreatorController::class, 'display']);
        });

        //! Blog routes
        Route::prefix('blogs')->group(function () {
            Route::get('/', [BlogController::class, 'index']);
            Route::get('/categories-dropdown', [BlogController::class, 'blogCategoriesDropdown']);
            Route::get('/{blog}', [BlogController::class, 'show']);
            Route::post('/', [BlogController::class, 'store']);
            Route::post('/{blog}', [BlogController::class, 'update']);
            Route::delete('/{blog}', [BlogController::class, 'destroy']);
            Route::put('/{blog}/translation', [BlogController::class, 'updateTranslations']);
            Route::patch('/{id}/toggle-featured', [BlogController::class, 'toggleFeatured']);
            Route::post('/{id}/review', [BlogController::class, 'review']);
        });

        // Blog categories CRUD (with translation)
        Route::prefix('blog-categories')->group(function () {
            Route::get('/', [BlogCategoryController::class, 'index']);
            Route::post('/', [BlogCategoryController::class, 'store']);
            Route::get('{id}', [BlogCategoryController::class, 'show'])->whereUuid('id');
            Route::put('{id}', [BlogCategoryController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [BlogCategoryController::class, 'destroy'])->whereUuid('id');
            Route::patch('{id}/toggle-active', [BlogCategoryController::class, 'toggleActive'])->whereUuid('id');
            Route::put('/{id}/translation', [BlogCategoryController::class, 'updateTranslations']);
        });

        //! Ads CRUD
        Route::prefix('ads')->group(function () {
            Route::get('/', [AdController::class, 'index']);
            Route::post('/', [AdController::class, 'store']);
            Route::get('{id}', [AdController::class, 'show']);
            Route::delete('{id}/translations/{locale}', [AdController::class, 'deleteTranslationsForLocale']);
            Route::post('{id}', [AdController::class, 'update']);
            Route::delete('{id}', [AdController::class, 'destroy']);
            // update ad translation
            Route::post('{id}/translation', [AdController::class, 'updateTranslations']);
            // sync banner ads to blog
            Route::put(
                'blogs/{blogId}/banner-ads/sync',
                [AdController::class, 'syncBannerAds']
            );
            // sync interstitial ads to blog
            Route::put(
                'blogs/{blogId}/interstitial-ads/sync',
                [AdController::class, 'syncInterstitialAds']
            );
            // get ads for a blog by type
            Route::get(
                'blogs/{blogId}/{adType}-ads',
                [AdController::class, 'getAdsForBlogByType']
            );
            // sync banner ads to topic
            Route::post(
                'topics/{topicId}/banner-ads/sync',
                [AdController::class, 'syncBannerAdsForTopic']
            );
            // get banner ads for a topic
            Route::get(
                'topics/{topicId}/banner-ads',
                [AdController::class, 'getBannerAdsByTopic']
            );
            // list super ads
            Route::get(
                'super-ads/list',
                [AdController::class, 'listSuperAds']
            );
            // mark as super ad
            Route::patch(
                '{id}/toggle-super',
                [AdController::class, 'toggleSuperAd']
            );
            // update super ad order
            Route::post(
                'super-ads/order',
                [AdController::class, 'updateOrderOfSuperAds']
            );
        });

        // Admin Reports
        Route::prefix('reports')->group(function () {
            Route::get('/blog-performance/{blogId}', [AdsReportController::class, 'index']);
            Route::post('/compare-ad-by-languages', [AdsReportController::class, 'compareAdByLanguages']);
            // super ads report
            Route::get('/super-ads-performance', [SuperAdsReportController::class, 'index']);
            // compare super ad performance across languages
            Route::post('/compare-super-ad-by-languages', [SuperAdsReportController::class, 'compareSuperAdByLanguages']);
        });

        // community forum routes
        Route::prefix('forum')->group(function () {
            Route::get('/topics', [ForumController::class, 'list']);
            Route::post('/topics/{id}/moderate', [ForumController::class, 'moderate']);
            // ai content check
            Route::post('/topics/{id}/ai-check', [ForumController::class, 'aiReview']);
            Route::patch('/comments/{id}/visibility', [ForumController::class, 'toggleVisibility']);
            Route::delete('/comments/{id}', [ForumController::class, 'destroy']);
            Route::post('/flag', [ForumController::class, 'flag']); // flag topic or comment
            // flag list
            Route::get('/flags', [ForumController::class, 'flagList']);
        });

        //! Badges CRUD
        Route::prefix('forum/badges')->group(function () {
            Route::get('/', [BadgeController::class, 'index']);
            Route::post('/', [BadgeController::class, 'store']);
            Route::get('/{id}', [BadgeController::class, 'show']);
            Route::put('/{id}', [BadgeController::class, 'update']);
            Route::delete('/{id}', [BadgeController::class, 'destroy']);
        });

        //! Leagues CRUD
        Route::prefix('leagues')->group(function () {
            Route::get('/', [LeagueController::class, 'index']);
            Route::get('/{id}', [LeagueController::class, 'show']);
            Route::post('/', [LeagueController::class, 'store']);
            Route::put('{id}', [LeagueController::class, 'update']);
            Route::patch('/{id}/toggle', [LeagueController::class, 'toggleStatus']);
            Route::delete('/{id}/translations/{locale}', [LeagueController::class, 'deleteTranslationsForLocale']);
            Route::post('/{id}/translation', [LeagueController::class, 'updateTranslations']);
            Route::delete('/{id}', [LeagueController::class, 'destroy']);
        });


        //! Newsletter: export subscribers for marketing
        Route::get('newsletter/export', [NewsletterController::class, 'exportCsv']);

        //! Creator requests (from referral page "Join as Creator" form)
        Route::prefix('creator-requests')->group(function () {
            Route::get('/', [AdminCreatorRequestController::class, 'index']);
            Route::get('/{id}', [AdminCreatorRequestController::class, 'show'])->whereUuid('id');
        });

        //! Refferal System (settings: user_earn_xp_per_referral, influencer_earn_xp_per_referral, referred_user_earn_xp, base_urls)
        Route::prefix('refferal')->group(function () {
            Route::get('settings', [ReferralController::class, 'getSettings']);
            Route::post('settings', [ReferralController::class, 'updateSettings']);
            Route::get('recent-joined', [ReferralController::class, 'recentJoined']);
            Route::get('admin-analytics', [ReferralController::class, 'adminAnalytics']);
            Route::get('users', [ReferralController::class, 'listUsersByRole']);
            Route::post('users/toggle-role', [ReferralController::class, 'toggleUserRole']);
            // Per-user (influencer) analytics for admin Create Influencer → Analytics page
            Route::get('user/{userId}/analytics', [ReferralController::class, 'analyticsByUser'])->whereUuid('userId');
            Route::get('user/{userId}/recent-joined', [ReferralController::class, 'recentJoinedByUser'])->whereUuid('userId');
        });

        // Author API
        Route::prefix('author')->group(function () {
            Route::get('requests', [AuthorController::class, 'index']);
            Route::post('requests/{id}/action', [AuthorController::class, 'action']);
        });

        // Creator API
        Route::prefix('creator')->group(function () {
            Route::get('requests', [RoleRequestController::class, 'index']);
            Route::post('requests/{id}/action', [RoleRequestController::class, 'action']);
        });

        // Podcast Categories CRUD
        Route::prefix('podcast-categories')->group(function () {
            // Category management (admin CRUD)
            Route::get('',           [PodcastCategoryController::class, 'index']);
            Route::get('{category}', [PodcastCategoryController::class, 'show'])->whereUuid('category');
            Route::post('',                [PodcastCategoryController::class, 'store']);
            Route::put('{category}',      [PodcastCategoryController::class, 'update'])->whereUuid('category');
            Route::delete('{category}',   [PodcastCategoryController::class, 'destroy'])->whereUuid('category');
            Route::post('/{id}/translation', [PodcastCategoryController::class, 'updateTranslations']);
        });

        // Podcast management by admin
        Route::prefix('podcasts')->group(function () {
            // Full podcast listing (all statuses)
            Route::get('/', [PodcastController::class, 'adminIndex']);
            Route::get('{podcast}',     [PodcastController::class, 'show']);
            Route::post('/',              [PodcastController::class, 'store']);
            Route::put('{podcast}',     [PodcastController::class, 'update']);
            Route::delete('{podcast}',  [PodcastController::class, 'destroy']);
            Route::post('/{id}/translation', [PodcastController::class, 'updateTranslations']);

            // Approval workflow
            Route::post('{podcast}/approve',        [PodcastApprovalController::class, 'approve']);
            Route::post('{podcast}/reject',         [PodcastApprovalController::class, 'reject']);
            Route::get('{podcast}/approval-logs',   [PodcastApprovalController::class, 'approvalLogs']);

            // Visibility & feature toggles
            Route::post('{podcast}/toggle-active',  [PodcastApprovalController::class, 'toggleActive']);
            Route::post('{podcast}/toggle-featured', [PodcastApprovalController::class, 'toggleFeatured']);
            Route::post('{podcast}/toggle-live',    [PodcastApprovalController::class, 'toggleLive']);
        });

        // Award Management
        Route::prefix('awards')->group(function () {
            Route::get('/categories', [AwardAdminController::class, 'indexCategory']);
            Route::get('/categories/{id}', [AwardAdminController::class, 'getCategory']);
            Route::post('/categories', [AwardAdminController::class, 'storeCategory']);
            Route::put('/categories/{id}/translations', [AwardAdminController::class, 'updateTranslations']);
            Route::put('/categories/{id}', [AwardAdminController::class, 'updateCategory']);
            Route::delete('/categories/{id}', [AwardAdminController::class, 'deleteCategory']);
            Route::post('/assign-nominees', [AwardAdminController::class, 'assignNominees']);
            Route::post('/declare-winner', [AwardAdminController::class, 'declareWinner']);
            Route::get('/categories/{categoryId}/nominees', [AwardAdminController::class, 'getCategoryNominees'])->whereUuid('categoryId');
            Route::get('/winner-history', [AwardWinnerHistoryController::class, 'index']);
        });

        // Level management
        Route::prefix('levels')->group(function () {
            Route::get('/', [LevelController::class, 'index']);
            Route::get('/{id}', [LevelController::class, 'show']);
            Route::post('/', [LevelController::class, 'store']);
            Route::put('/{id}', [LevelController::class, 'update']);
            Route::delete('/{id}', [LevelController::class, 'destroy']);
        });

        // Achievement management
        Route::prefix('achievements')->group(function () {
            Route::get('/', [AchievementController::class, 'index']);
            Route::get('/{id}', [AchievementController::class, 'show']);
            Route::post('/', [AchievementController::class, 'store']);
            Route::put('/{id}', [AchievementController::class, 'update']);
            Route::delete('/{id}', [AchievementController::class, 'destroy']);
            Route::post('/{id}/translation', [AchievementController::class, 'updateTranslations']);
            // toggle achievement active/inactive status
            Route::patch('/{id}/toggle', [AchievementController::class, 'toggleActive']);
        });

        //season management
        Route::prefix('seasons')->group(function () {
            // List / View
            Route::get('/', [LeagueSeasonController::class, 'index']);
            Route::get('/{id}', [LeagueSeasonController::class, 'show']);

            // Create / Update
            Route::post('/', [LeagueSeasonController::class, 'store']);
            Route::put('/{id}', [LeagueSeasonController::class, 'update']);

            // Status Actions
            Route::post('/{id}/activate', [LeagueSeasonController::class, 'activate']);
            Route::post('/{id}/deactivate', [LeagueSeasonController::class, 'deactivate']);
            Route::post('/{id}/close', [LeagueSeasonController::class, 'close']);

            // Archive / Delete
            Route::post('/{id}/archive', [LeagueSeasonController::class, 'archive']);
            Route::delete('/{id}', [LeagueSeasonController::class, 'destroy']);
        });
    });
});
