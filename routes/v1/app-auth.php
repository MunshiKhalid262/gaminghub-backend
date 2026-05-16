<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\{
    AuthController,
    CreatorRequestController,
    AuthorController,
    AwardPublicController,
    ProfileController,
    GameController,
    TournamentController,
    ContentCreatorController,
    QuestController as UserQuestController,
    TeamsController,
    CommentController,
    FollowController,
    LiveStreamController,
    NotificationController,
    SocialLinkController,
    ReferralController,
    RoleRequestController
};
use App\Http\Controllers\API\AchievementController;
use App\Http\Controllers\API\Forum\{
    ForumTopicController,
    ForumCommentController,
    ForumVoteController
};
use App\Http\Controllers\API\Podcast\PodcastEngagementController;

Route::middleware('auth:sanctum')->group(function () {

    Route::prefix('app')->middleware(['user', 'guest.restrict'])->group(function () {

        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::post('change-password', [AuthController::class, 'changePassword']);

        // Referral code API
        Route::get('referral-code', [AuthController::class, 'getOrCreateMyReferralCode']);

        Route::post('update-profile', [ProfileController::class, 'updateProfile']);


        //! Games API
        Route::prefix('games')->group(function () {
            Route::get('/my/games', [GameController::class, 'myCreatedGames']);
            Route::get('/my/games/{id}', [GameController::class, 'myCreatedGame']);  // Get specific game by ID created by user
            Route::post('/register-new-game', [GameController::class, 'registerNewGame']);
            Route::post('/update-user-game/{game}', [GameController::class, 'updateUserGame']);
        });

        //! Content Creator API
        Route::prefix('social-hub')->group(function () {
            Route::post('/content', [ContentCreatorController::class, 'store']);
            Route::get('/games', [ContentCreatorController::class, 'getGamesForDropdown']);
        });

        Route::prefix('content-items')->group(function () {
            Route::get('/me/list', [ContentCreatorController::class, 'show']);
            Route::patch('/{id}', [ContentCreatorController::class, 'update']);
            Route::delete('/{content}', [ContentCreatorController::class, 'destroy']);
            Route::post('/{id}/like-toggle', [ContentCreatorController::class, 'toggleLike']);
            Route::post('/streams/{streamId}/comments', [LiveStreamController::class, 'postComment']);
            Route::get('/streams/{streamId}/comments', [LiveStreamController::class, 'getComments']);
            Route::post('/streams/{streamId}/reactions', [LiveStreamController::class, 'postReaction']);
            Route::post('/streams/{streamId}/polls', [LiveStreamController::class, 'createPoll']);
            Route::post('/streams/{streamId}/polls/{pollId}/vote', [LiveStreamController::class, 'votePoll']);
            Route::get('/streams/{streamId}/poll', [LiveStreamController::class, 'getPoll']);
        });

        //! Quests CRUD
        Route::prefix('quests')->group(function () {
            // Route::get('/', [UserQuestController::class, 'index']);
            Route::get('/summary', [UserQuestController::class, 'getQuestSummary']);
            Route::post('/claim-streak/{quest}', [UserQuestController::class, 'streakBonusClaim']);
            Route::post('/{quest}/claim', [UserQuestController::class, 'claim']);
        });

        // ! Tournament API ......
        Route::prefix('tournaments')->group(function () {
            Route::get('/get-teams-for-tournament/{identifier}', [TeamsController::class, 'getTeamsForTournament']); // Get teams where user is a manager (for tournament registration)
            Route::get('/get-team-members-for-tournament/{identifier}', [TeamsController::class, 'getTeamMembersForTournament']); // Get combined list of managers and members for a team in a tournament (requires team_id query param)
            Route::post('/register-tournament/{team_id}/{tournament_id}', [TeamsController::class, 'registerTeamForTournament']); // Register a team for a tournament (requires team_id and tournament_id in body)
            Route::post('/register-solo-tournament/{tournament_id}', [TournamentController::class, 'registerSoloTournament']); // Register logged-in user for a solo tournament
            Route::get('/follow/{tournament}', [TournamentController::class, 'getTournamentFollowStatus']); // GET: check if logged-in user follows tournament (by id/alias). Returns { is_following: true|false }
            Route::post('/follow/{tournament}', [TournamentController::class, 'toggleTournamentFollow']); // POST: toggle follow/unfollow tournament (by id/alias). Returns { is_following, followers_count }
        });


        Route::prefix('quest-completions')->group(function () {
            Route::post('{completionId}/final-claim', [UserQuestController::class, 'finalClaim']);
        });

        //! Teams API ......
        Route::prefix('teams')->group(function () {

            //! Fresh Api's ......
            Route::get('/my-followed-teams', [TeamsController::class, 'getMyFollowedTeams']);
            Route::get('/my-teams', [TeamsController::class, 'getMyTeams']);  // Get paginated list of teams where user is manager or approved member (includes points, victories, members count for modal display)
            Route::get('/pending-join-requests', [TeamsController::class, 'getPendingJoinRequestsByTeamId']); // Get pending join requests for a team (requires team_id query param)
            Route::post('/approve-join-request', [TeamsController::class, 'acceptJoinRequest']); // Manager approves a join request (requires member_id in body)
            Route::post('/reject-join-request', [TeamsController::class, 'rejectJoinRequest']); // Manager rejects a join request - hard deletes the record (requires member_id in body)
            // Disputes CRUD APIs
            Route::get('/disputes', [TeamsController::class, 'getDisputes']); // Get disputes for a team (requires team_id query param)
            Route::post('/disputes', [TeamsController::class, 'createDispute']); // Create a new dispute (requires team_id, subject, description, status_id in body)
            Route::get('/disputes/{id}', [TeamsController::class, 'getDisputeById']); // Get dispute by ID
            Route::put('/disputes/{id}', [TeamsController::class, 'updateDispute']); // Update dispute (requires subject, description, status_id, state in body)
            Route::delete('/disputes/{id}', [TeamsController::class, 'deleteDispute']); // Delete dispute (soft delete)
            Route::get('/dispute-statuses', [TeamsController::class, 'getDisputeStatuses']); // Get all dispute statuses
            // Team Invite api's 
            Route::post('/team-invites', [TeamsController::class, 'createTeamInvite']); // Create a team invite as manager
            Route::get('/search-people-for-invite', [TeamsController::class, 'searchPeopleForInvite']); // Search people by name/email for team invite, excluding existing members/managers/invited
            Route::get('/invitations', [TeamsController::class, 'getMyInvitations']); // Get invitations for logged-in user with team info
            Route::get('/sent-invites', [TeamsController::class, 'getSentTeamInvites']); // Get all team invites sent by manager (optional team_id filter)
            Route::post('/accept-invitation', [TeamsController::class, 'acceptInvitation']); // Accept a team invitation and become member
            Route::post('/reject-invitation', [TeamsController::class, 'rejectInvitation']); // Reject a team invitation (delete invite)
            // Team Tournament Registration API

            // Team Notes CRUD APIs
            Route::get('/team-notes', [TeamsController::class, 'getTeamNotes']); // Get notes for a team (requires team_id query param)
            Route::post('/team-notes', [TeamsController::class, 'createTeamNote']); // Create a team note (requires team_id, title, description, type in body)
            Route::put('/team-notes/{id}', [TeamsController::class, 'updateTeamNote']); // Update team note (requires title, description, type in body)
            Route::delete('/team-notes/{id}', [TeamsController::class, 'deleteTeamNote']); // Delete team note (soft delete)
            // Team Members APIs
            Route::get('/team-members-managers', [TeamsController::class, 'getTeamMembersAndManagers']); // Get members and managers for a team (requires team_id query param, shows "You" for logged-in user)
            Route::post('/remove-team-member', [TeamsController::class, 'removeTeamMember']); // Remove a user from team members (requires team_id and user_id in body)
            // Team Announcements CRUD APIs
            Route::get('/team-announcements', [TeamsController::class, 'getTeamAnnouncements']); // Get announcements for a team (requires team_id query param)
            Route::post('/team-announcements', [TeamsController::class, 'createTeamAnnouncement']); // Create a team announcement (requires team_id, title, description in body)
            Route::put('/team-announcements/{id}', [TeamsController::class, 'updateTeamAnnouncement']); // Update team announcement (requires title, description in body)
            Route::delete('/team-announcements/{id}', [TeamsController::class, 'deleteTeamAnnouncement']); // Delete team announcement (soft delete)
            //! Fresh Api's End ......

            // ! Teams Creation Apis ......
            Route::post('save-team', [TeamsController::class, 'saveTeam']);  // Save a team
            Route::get('users', [TeamsController::class, 'getUsersForDropdown']);  // Fetch users for dropdown with search and filter

            Route::get('games', [TeamsController::class, 'getGames']);  // Fetch games with search and pagination
            Route::get('play-styles', [TeamsController::class, 'getPlayStyles']);  // Fetch play styles with search (full list)
            Route::get('skill-levels', [TeamsController::class, 'getSkillLevels']);  // Fetch skill levels with search (full list)

            // ! Teams Home Page Apis ......
            Route::get('pending-join-requests', [TeamsController::class, 'getPendingJoinRequests']);  // Get pending join requests for managed teams
            Route::post('accept-join-request', [TeamsController::class, 'acceptJoinRequest']);  // Accept join request by manager
            Route::post('submit-join-request', [TeamsController::class, 'submitJoinRequest']);  // Submit a join request for a player (accepts team_id or team_slug in body)
            Route::post('follow/{identifier}', [TeamsController::class, 'toggleFollowTeam']);  // Toggle follow/unfollow a team (accepts team ID or slug as path param)



        });

        //! social connect
        Route::prefix('social')->group(function () {
            // Step 1: Redirect to provider’s OAuth page
            Route::post('/connect/{provider}', [SocialLinkController::class, 'connect'])
                ->where('provider', 'twitter|discord|twitch|telegram');
            Route::post('/connect-twitch', [SocialLinkController::class, 'linkTwitch'])
                ->where('provider', 'twitch');

            // (Optional) For future revoke/disconnect
            Route::delete('/disconnect/{provider}', [SocialLinkController::class, 'disconnect'])
                ->where('provider', 'twitter|discord');
        });

        //! Leaderboard
        // Route::get('leaderboard', [LeaderboardController::class, 'index']);

        // comments
        Route::prefix('content/comments')->group(function () {
            Route::post('/', [CommentController::class, 'store']);
            Route::get('/{content_item_id}', [CommentController::class, 'index']);
            Route::post('/{id}/like', [CommentController::class, 'toggleLike']);
            Route::delete('/{id}', [CommentController::class, 'destroy']);
        });

        //! Follow routes
        Route::prefix('creator')->group(function () {
            Route::get('/followers', [FollowController::class, 'followersList']);
            Route::get('/following', [FollowController::class, 'followingList']);
            Route::get('/suggested', [FollowController::class, 'suggestedUsers']);
            Route::get('/mutuals', [FollowController::class, 'mutualList']);
            Route::post('/{creatorId}/follow', [FollowController::class, 'toggleFollow']);
            Route::post('/toggle-live', [LiveStreamController::class, 'toggleLive']);
        });

        //! community forum routes
        Route::prefix('forum')->group(function () {
            Route::post('/topics', [ForumTopicController::class, 'store']);
            Route::put('/topics/{id}', [ForumTopicController::class, 'update']);
            Route::delete('/topics/{topic}', [ForumTopicController::class, 'destroy']);
            Route::post('/topics/upload-image', [ForumTopicController::class, 'uploadImage']);
            Route::post('comments', [ForumCommentController::class, 'store']);
            Route::post('/topics/{id}/vote', [ForumVoteController::class, 'topicVote']);
            Route::post('/comments/{id}/vote', [ForumVoteController::class, 'commentVote']);
            // suggest tags
            Route::get('/tags/suggest', [App\Http\Controllers\API\ForumTagController::class, 'suggest']);
        });


        // Creator access request (from referral page "Join as Creator" form)
        Route::post('creator-request', [CreatorRequestController::class, 'store']);

        // ! Referral API ......
        Route::prefix('referral')->group(function () {
            Route::get('/stats-influencer', [ReferralController::class, 'getStatsInfluencer']);
            Route::get('/history-influencer', [ReferralController::class, 'getHistoryInfluencer']);
            Route::get('/stats-user', [ReferralController::class, 'getStatsUser']);
            Route::get('/history-user', [ReferralController::class, 'getHistoryUser']);
            Route::get('/influencer-code-modify', [ReferralController::class, 'getInfluencerCodeModify']);
            Route::post('/influencer-code-modify', [ReferralController::class, 'postInfluencerCodeModify']);
            Route::get('/influencer-code-validate', [ReferralController::class, 'getInfluencerCodeValidate']);
        });

        // ! Author API ......
        Route::prefix('author')->group(function () {
            Route::post('/request', [AuthorController::class, 'requestAuthor']);
        });

        // Creator Role Request API
        Route::prefix('creator')->group(function () {
            Route::post('/request', [RoleRequestController::class, 'requestCreator']);
        });

        // Podcast Engagement APIs
        Route::prefix('podcasts')->group(function () {
            // Podcast like toggle
            Route::post('{podcastId}/like', [PodcastEngagementController::class, 'toggleLike']);

            // Comment CRUD
            Route::post('{podcastId}/comments', [PodcastEngagementController::class, 'addComment']);
            Route::put('{podcastId}/comments/{commentId}', [PodcastEngagementController::class, 'updateComment']);
            Route::delete('{podcastId}/comments/{commentId}', [PodcastEngagementController::class, 'deleteComment']);

            // Comment like toggle
            Route::post('{podcastId}/comments/{commentId}/like', [PodcastEngagementController::class, 'toggleCommentLike']);
        });

        // ! Awards Voting API ......
        Route::prefix('awards')->group(function () {
            Route::post('/vote', [AwardPublicController::class, 'submitVote']);
        });

        // achievements API
        // routes/api.php  — auth protected
        Route::prefix('achievements')->middleware('auth:sanctum')->group(function () {
            Route::get('/',              [AchievementController::class, 'index']);
            Route::get('/earned',        [AchievementController::class, 'earned']);
            Route::get('/summary',       [AchievementController::class, 'summary']);
            Route::post('/mark-notified', [AchievementController::class, 'markNotified']);
        });

        // Notifications API
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('/{id}/mark-read', [NotificationController::class, 'markAsRead']);
            Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead']);
        });
    });
});
