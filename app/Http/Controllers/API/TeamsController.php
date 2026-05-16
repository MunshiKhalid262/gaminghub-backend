<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{Team, TeamMember, TeamManager, TeamFollow, User, Game, Status, TeamDispute, TeamDisputeStatus, TeamInvite, TeamNote, TeamTournamentOwn, TeamTrophyOwn, Tournament, TeamAnnouncement, TeamsTournamentRegistration, TeamMemberForTournament};
use App\Helpers\{ApiResponse, TranslationHelper};
use App\Constants\EmailTemplate as EmailTemplateConst;
use App\Constants\TournamentStatus as TournamentStatusConstant;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use App\Services\{TeamsService, TranslationService};
use App\Services\Mail\MailerContract;
use App\Services\Storage\S3StorageService;
use App\Jobs\SendTeamTournamentRegistrationEmails;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;

class TeamsController extends Controller
{
  protected TeamsService $teamsService;
  protected TranslationService $translationService;
  protected MailerContract $mailer;
  protected S3StorageService $storage;

  public function __construct(TeamsService $teamsService, TranslationService $translationService, MailerContract $mailer, S3StorageService $storage)
  {
    $this->teamsService = $teamsService;
    $this->translationService = $translationService;
    $this->mailer = $mailer;
    $this->storage = $storage;
  }


  public function saveTeam(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate optional image upload and member_ids
      $request->validate([
        'image' => 'sometimes|file|image|max:5120', // up to 5MB
        'member_ids' => 'sometimes|array',
        'member_ids.*' => 'uuid|exists:users,id',
      ]);

      $data = $request->all();
      if ($request->hasFile('image') && $request->file('image') instanceof UploadedFile) {
        // Map incoming image to icon handled by TeamsService
        $data['icon'] = $request->file('image');
      }
      // Add creator user_id to data
      $data['user_id'] = $user->id;

      // Extract member_ids before passing to teamsCRUD
      $memberIds = $request->input('member_ids', []);
      unset($data['member_ids']);

      $team = $this->teamsService->teamsCRUD('create', $data);

      // Add team members if member_ids provided
      if (!empty($memberIds) && isset($team->id)) {
        foreach ($memberIds as $memberId) {
          // Skip if creator is in the list (already added as manager)
          if ($memberId === $user->id) {
            continue;
          }

          // Check if member already exists
          $existingMember = TeamMember::where('team_id', $team->id)
            ->where('user_id', $memberId)
            ->first();

          if (!$existingMember) {
            TeamMember::create([
              'id' => (string) Str::uuid(),
              'team_id' => $team->id,
              'user_id' => $memberId,
              'is_admin_approved' => false,
              'is_manager_approved' => true, // Auto-approve when added by creator
            ]);
          }
        }
      }

      return ApiResponse::success($team, $this->translationService->getTranslationForApiResponse('team_saved', 'messages'));
    } catch (\Exception $e) {
      Log::error($e->getMessage());
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Create a team invite for a user.
   *
   * Logged-in user must be a manager of the given team.
   * Body params:
   * - team_id (uuid, required)
   * - user_id (uuid, required)
   */
  public function createTeamInvite(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'user_id' => 'required|uuid|exists:users,id',
        'manager_id' => 'required|uuid|exists:users,id',
      ]);

      $teamId = $validated['team_id'];
      $invitedUserId = $validated['user_id'];
      $managerId = $validated['manager_id'];

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Ensure the manager_id matches the authenticated user
      if ($user->id !== $managerId) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 403);
      }

      // Prevent sending invite to self
      if ($user->id === $invitedUserId) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('cannot_invite_self', 'messages'), 422);
      }

      // Create or fetch existing invite (unique on user_id + team_id)
      $invite = TeamInvite::firstOrCreate(
        [
          'user_id' => $invitedUserId,
          'team_id' => $teamId,
        ],
        [
          'manager_id' => $managerId,
        ]
      );

      // Update manager_id if invite already existed
      if (!$invite->wasRecentlyCreated && $invite->manager_id !== $managerId) {
        $invite->manager_id = $managerId;
        $invite->save();
      }

      // Send email notification to invited user (only on new invite)
      try {
        if ($invite->wasRecentlyCreated) {
          $invitedUser = User::find($invitedUserId);
          $team = Team::find($teamId);

          if ($invitedUser && $invitedUser->email && $team) {
            $this->mailer->send($invitedUser->email, EmailTemplateConst::TEAM_NOTIFICATION, [
              'user_name' => $invitedUser->name ?? 'User',
              'team_name' => $team->team_name ?? 'Team',
              'action' => 'invited as member',
              'message' => '<p>You have received an invitation to join the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
            ]);
            Log::info('Team invite email sent', [
              'team_id' => $teamId,
              'invited_user_id' => $invitedUserId,
              'email' => $invitedUser->email,
            ]);
          }
        }
      } catch (\Throwable $e) {
        Log::warning('Failed to send team invite email', [
          'error' => $e->getMessage(),
          'team_id' => $teamId,
          'invited_user_id' => $invitedUserId,
        ]);
      }

      return ApiResponse::success(
        $invite,
        $this->translationService->getTranslationForApiResponse('team_invite_created', 'messages')
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Create Team Invite Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id ?? null,
        'team_id' => $request->input('team_id'),
        'invited_user_id' => $request->input('user_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all games with search and pagination support
   */
  public function getGames(Request $request)
  {
    try {
      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
        'all' => 'sometimes|boolean',
      ]);

      // Prepare filters
      $filters = [];

      if ($request->filled('search')) {
        $filters['search'] = $request->get('search');
      }

      // If page and per_page not present, make all=true by default
      if (!$request->filled('page') && !$request->filled('per_page')) {
        $filters['all'] = true;
      } else {
        // Use pagination if page or per_page is provided
        if ($request->filled('per_page')) {
          $filters['per_page'] = $request->get('per_page');
        }

        if ($request->filled('page')) {
          $filters['page'] = $request->get('page');
        }
      }

      // Override with explicit all flag if provided
      if ($request->boolean('all')) {
        $filters['all'] = true;
        // Remove pagination params if all=true
        unset($filters['page'], $filters['per_page']);
      }

      // Get games using service
      $games = $this->teamsService->getAllGames($filters);

      return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('games_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->errors(), 422);
    } catch (\Exception $e) {
      Log::error('Get Games Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all play styles with search support (full list, no pagination)
   */
  public function getPlayStyles(Request $request)
  {
    try {
      // Validate query parameters
      $request->validate([
        'search' => 'sometimes|string|max:255',
      ]);

      // Prepare filters
      $filters = [];

      if ($request->filled('search')) {
        $filters['search'] = $request->get('search');
      }

      // Get play styles using service (list returns full list with optional search)
      $playStyles = $this->teamsService->playerstyle_crud('list', $filters);

      return ApiResponse::success($playStyles, $this->translationService->getTranslationForApiResponse('play_styles_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->errors(), 422);
    } catch (\Exception $e) {
      Log::error('Get Play Styles Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all skill levels with search support (full list, no pagination)
   */
  public function getSkillLevels(Request $request)
  {
    try {
      // Validate query parameters
      $request->validate([
        'search' => 'sometimes|string|max:255',
      ]);

      // Prepare filters
      $filters = [];

      if ($request->filled('search')) {
        $filters['search'] = $request->get('search');
      }

      // Get skill levels using service (list returns full list with optional search)
      $skillLevels = $this->teamsService->skill_level_crud('list', $filters);

      return ApiResponse::success($skillLevels, $this->translationService->getTranslationForApiResponse('skill_levels_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->errors(), 422);
    } catch (\Exception $e) {
      Log::error('Get Skill Levels Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get users list for dropdown with search and filter support
   */
  public function getUsersForDropdown(Request $request)
  {
    try {
      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
        'id' => 'sometimes|uuid|exists:users,id',
      ]);

      $query = User::query()
        ->select('id', 'name', 'username', 'email', 'avatar', 'is_verified')
        ->where('is_guest', false);

      // Filter by user ID if provided
      if ($request->filled('id')) {
        $query->where('id', $request->get('id'));
      }

      // Search by name or username
      if ($request->filled('search')) {
        $search = $request->get('search');
        $query->where(function ($q) use ($search) {
          $q->where('name', 'LIKE', "%{$search}%")
            ->orWhere('username', 'LIKE', "%{$search}%")
            ->orWhere('email', 'LIKE', "%{$search}%");
        });
      }

      // Pagination
      $perPage = $request->get('per_page', 20);
      $users = $query->paginate($perPage);

      // Format response for dropdown
      $formattedUsers = $users->map(function ($user) {
        return [
          'id' => $user->id,
          'name' => $user->name,
          'username' => $user->username,
          'email' => $user->email,
          'avatar' => $user->avatar,
          'is_verified' => $user->is_verified,
        ];
      });

      return ApiResponse::success([
        'data' => $formattedUsers,
        'pagination' => [
          'current_page' => $users->currentPage(),
          'per_page' => $users->perPage(),
          'total' => $users->total(),
          'last_page' => $users->lastPage(),
        ],
      ], $this->translationService->getTranslationForApiResponse('users_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->errors(), 422);
    } catch (\Exception $e) {
      Log::error('Get Users For Dropdown Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Search people (users) for sending team invites.
   *
   * - Requires authenticated user.
   * - Requires team_id (uuid) of the team for which invite search is being performed.
   * - By default returns paginated list of users on the platform (excluding guests, team managers, team members and already invited users).
   * - When search term is provided, returns full (non‑paginated) result set.
   *
   * Query params:
   * - team_id (uuid, required)
   * - search (string, optional) - filters by name and email
   * - per_page (int, optional, default: 20) - only used when search is NOT provided
   * - page (int, optional, default: 1) - only used when search is NOT provided
   */
  public function searchPeopleForInvite(Request $request)
  {
    try {
      $authUser = $request->user('sanctum');

      if (!$authUser) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate query parameters
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'search' => 'sometimes|string|max:255',
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
      ]);

      $teamId = $request->get('team_id');

      // Ensure the requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($authUser->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Collect user IDs that must be excluded from search results:
      // - Existing managers (active, not soft deleted)
      // - Existing members (any state – pending or approved)
      // - Already invited users
      $managerIds = TeamManager::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->pluck('user_id')
        ->toArray();

      $memberIds = TeamMember::where('team_id', $teamId)
        ->pluck('user_id')
        ->toArray();

      $invitedIds = TeamInvite::where('team_id', $teamId)
        ->pluck('user_id')
        ->toArray();

      $excludedUserIds = array_unique(array_merge($managerIds, $memberIds, $invitedIds));

      // Base query: non-guest users on the platform
      $query = User::query()
        ->select('id', 'name', 'username', 'email', 'avatar', 'is_verified')
        ->where('is_guest', false);

      if (!empty($excludedUserIds)) {
        $query->whereNotIn('id', $excludedUserIds);
      }

      // Apply search by name and email if provided
      $hasSearch = $request->filled('search');
      if ($hasSearch) {
        $search = $request->get('search');
        $query->where(function ($q) use ($search) {
          $q->where('name', 'LIKE', "%{$search}%")
            ->orWhere('email', 'LIKE', "%{$search}%");
        });
      }

      // When search is present -> return full list without pagination
      if ($hasSearch) {
        $users = $query->orderBy('name')->get();

        $formattedUsers = $users->map(function ($user) {
          return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'avatar' => $user->avatar,
            'is_verified' => $user->is_verified,
          ];
        });

        return ApiResponse::success([
          'data' => $formattedUsers,
        ], $this->translationService->getTranslationForApiResponse('users_fetched', 'messages'));
      }

      // Default behaviour (no search): return paginated users
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      $users = $query->orderBy('name')->paginate($perPage, ['*'], 'page', $page);

      $formattedUsers = $users->getCollection()->map(function ($user) {
        return [
          'id' => $user->id,
          'name' => $user->name,
          'username' => $user->username,
          'email' => $user->email,
          'avatar' => $user->avatar,
          'is_verified' => $user->is_verified,
        ];
      });

      $response = [
        'data' => $formattedUsers,
        'pagination' => [
          'current_page' => $users->currentPage(),
          'per_page' => $users->perPage(),
          'total' => $users->total(),
          'last_page' => $users->lastPage(),
        ],
      ];

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('users_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Search People For Invite Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'team_id' => $request->input('team_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get pending join requests for a specific team
   * Returns pending requests where neither admin nor manager has approved
   * Requires team_id query parameter
   */
  public function getPendingJoinRequests(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate team_id parameter
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');

      // Check if the user is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Get pending join requests for this team
      // Pending means: is_admin_approved = false AND is_manager_approved = false (neither has approved)
      $pendingRequests = TeamMember::where('team_id', $teamId)
        ->where('is_admin_approved', false)
        ->where('is_manager_approved', false)
        ->with(['user' => function ($query) {
          $query->select('id', 'name', 'email', 'username', 'avatar', 'bio', 'is_verified');
        }])
        ->orderBy('created_at', 'desc')
        ->get();

      // Format the response
      $formattedRequests = $pendingRequests->map(function ($request) {
        $userData = null;
        if ($request->user) {
          $userData = [
            'id' => $request->user->id,
            'name' => $request->user->name,
            'email' => $request->user->email,
            'username' => $request->user->username,
            'avatar' => $request->user->avatar,
            'bio' => $request->user->bio,
            'is_verified' => $request->user->is_verified ?? false,
          ];
          // Append presigned URL for avatar using service method
          $userData = $this->teamsService->appendAvatarUrl($userData);
        }

        return [
          'id' => $request->id,
          'user_id' => $request->user_id,
          'user' => $userData,
          'is_admin_approved' => $request->is_admin_approved,
          'is_manager_approved' => $request->is_manager_approved,
          'requested_at' => $request->created_at,
        ];
      });

      $response = [
        'team_id' => $teamId,
        'pending_requests' => $formattedRequests,
        'total_pending' => $formattedRequests->count(),
      ];

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('pending_requests_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Pending Join Requests Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'team_id' => $request->input('team_id'),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Submit a join request for a player to a team
   */
  public function submitJoinRequest(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Get team identifier from request (could be team_id or team_slug)
      $teamIdentifier = $request->input('team_id') ?? $request->input('team_slug');

      if (empty($teamIdentifier)) {
        return ApiResponse::error('Either team_id or team_slug is required', 422);
      }

      // Validate player_id
      $validated = $request->validate([
        'player_id' => 'required|uuid|exists:users,id',
      ]);

      // Determine if identifier is UUID or slug and find team
      $team = Str::isUuid($teamIdentifier)
        ? Team::where('id', $teamIdentifier)->first()
        : Team::where('slug', $teamIdentifier)->first();

      if (!$team) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found', 404);
      }

      $teamId = $team->id;

      // Prevent duplicate or existing memberships
      $existingMember = TeamMember::where('team_id', $teamId)
        ->where('user_id', $validated['player_id'])
        ->first();

      if ($existingMember) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('join_request_already_exists', 'messages'), 409);
      }

      // Check team capacity for approved members
      $approvedCount = TeamMember::where('team_id', $teamId)
        ->where('is_admin_approved', true)
        ->where('is_manager_approved', true)
        ->count();

      if (!empty($team->team_size) && $approvedCount >= $team->team_size) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_is_full', 'messages'), 422);
      }

      // Create pending join request
      $member = TeamMember::create([
        'id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'user_id' => $validated['player_id'],
        'is_admin_approved' => false,
        'is_manager_approved' => false,
      ]);

      Log::info('Join request submitted', [
        'team_id' => $teamId,
        'team_identifier' => $validated['team_id'] ?? $validated['team_slug'],
        'player_id' => $validated['player_id'],
        'submitted_by' => $user->id,
      ]);

      return ApiResponse::success($member, $this->translationService->getTranslationForApiResponse('join_request_submitted', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Submit Join Request Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'team_id' => $request->input('team_id'),
        'team_slug' => $request->input('team_slug'),
        'player_id' => $request->input('player_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Accept a join request for a team
   * Manager approves the join request by setting is_manager_approved to true
   */
  public function acceptJoinRequest(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate request
      $validated = $request->validate([
        'member_id' => 'required|uuid|exists:team_members,id',
      ]);

      // Approve join request using service
      $response = $this->teamsService->approveJoinRequestByManager($validated['member_id'], $user->id);

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('join_request_approved', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      $errorMessage = $e->getMessage();

      // Handle specific error messages
      if (str_contains($errorMessage, 'not found')) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('join_request_not_found', 'messages'), 404);
      }
      if (str_contains($errorMessage, 'not a manager')) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      Log::error('Accept Join Request Error: ' . $errorMessage, [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'member_id' => $request->input('member_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Reject a join request for a team
   * Manager rejects the join request by hard deleting the record
   */
  public function rejectJoinRequest(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate request
      $validated = $request->validate([
        'member_id' => 'required|uuid|exists:team_members,id',
      ]);

      // Reject join request using service (hard delete)
      $result = $this->teamsService->rejectJoinRequestByManager($validated['member_id'], $user->id);

      return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('join_request_rejected', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      $errorMessage = $e->getMessage();

      // Handle specific error messages
      if (str_contains($errorMessage, 'not found')) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('join_request_not_found', 'messages'), 404);
      }
      if (str_contains($errorMessage, 'not a manager')) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      Log::error('Reject Join Request Error: ' . $errorMessage, [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'member_id' => $request->input('member_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Toggle follow/unfollow a team
   */
  public function toggleFollowTeam(Request $request, string $identifier)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Find team by ID or slug
      $team = Str::isUuid($identifier)
        ? Team::where('id', $identifier)->first()
        : Team::where('slug', $identifier)->first();

      if (!$team) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found', 404);
      }

      $teamId = $team->id;

      // Check if user already follows this team
      $existing = TeamFollow::where('user_id', $user->id)
        ->where('team_id', $teamId)
        ->first();

      DB::beginTransaction();

      if ($existing) {
        // Unfollow - delete the follow record
        $existing->delete();
        $status = false;
        $message = $this->translationService->getTranslationForApiResponse('team_unfollowed', 'messages');
      } else {
        // Follow - create new follow record
        TeamFollow::create([
          'id' => \Illuminate\Support\Str::uuid(),
          'user_id' => $user->id,
          'team_id' => $teamId,
        ]);
        $status = true;
        $message = $this->translationService->getTranslationForApiResponse('team_followed', 'messages');
      }

      DB::commit();

      // Get updated follow count for the team
      $followCount = TeamFollow::where('team_id', $teamId)->count();

      Log::info('Team follow toggled', [
        'user_id' => $user->id,
        'team_id' => $teamId,
        'identifier' => $identifier,
        'is_following' => $status,
      ]);

      return ApiResponse::success([
        'is_following' => $status,
        'follow_count' => $followCount,
      ], $message);
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      DB::rollBack();
      Log::error('Toggle Follow Team Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'identifier' => $identifier,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get paginated list of all teams excluding ones the user manages or is already a member of
   */
  public function getFollowedTeams(Request $request)
  {
    try {
      // Since route is public, check for bearer token and authenticate if present
      $user = null;
      if ($request->bearerToken()) {
        // Try to authenticate with the token
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
          // Try alternative method
          $user = $request->user('sanctum');
        }
      }

      // Debug logging
      Log::info('Get Followed Teams - User check', [
        'bearer_token_present' => $request->bearerToken() ? 'yes' : 'no',
        'request_user' => $request->user('sanctum') ? $request->user('sanctum')->id : 'null',
        'auth_sanctum_user' => Auth::guard('sanctum')->user() ? Auth::guard('sanctum')->user()->id : 'null',
        'final_user' => $user ? $user->id : 'null',
      ]);

      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
        'primary_game_id' => 'sometimes|uuid|exists:games,id',
      ]);

      // Build query for all teams
      $query = Team::with(['translations', 'primaryGame'])
        ->whereNull('deleted_at');

      // Get user's managed and member team IDs for flag checking (if logged in)
      $userManagedTeamIds = [];
      $userMemberTeamIds = [];
      if ($user) {
        Log::info('Get Followed Teams');

        // Team IDs where user is manager
        $userManagedTeamIds = TeamManager::where('user_id', $user->id)
          ->pluck('team_id')
          ->map(function ($id) {
            return (string) $id;
          })
          ->toArray();

        Log::info('User managed team IDs: ' . json_encode($userManagedTeamIds));
        // Team IDs where user is approved member (approved by admin OR manager)
        $userMemberTeamIds = TeamMember::where('user_id', $user->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->pluck('team_id')
          ->map(function ($id) {
            return (string) $id;
          })
          ->toArray();
      }

      // Apply search filter
      if ($request->filled('search')) {
        TranslationHelper::applySearch($query, $request->get('search'), ['team_name', 'team_description']);
      }

      // Apply primary game filter
      if ($request->filled('primary_game_id')) {
        $query->where('primary_game_id', $request->get('primary_game_id'));
      }

      // Pagination
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      $teams = $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);

      // Process each team to add member counts and required details
      $teams->getCollection()->transform(function ($team) use ($user, $userManagedTeamIds, $userMemberTeamIds) {
        // Apply translations
        $team->applyTranslations();

        // Count total approved members (both admin and manager approved)
        $totalMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        $managerCount = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        // Check if logged-in user is manager or member of this team
        $isManager = false;
        $isMember = false;

        if ($user) {
          $teamIdString = (string) $team->id;
          $isManager = in_array($teamIdString, $userManagedTeamIds);
          $isMember = in_array($teamIdString, $userMemberTeamIds);
        }

        return [
          'id' => $team->id,
          'slug' => $team->slug,
          'team_name' => $team->team_name,
          'team_description' => $team->team_description,
          'icon' => $team->icon,
          'region' => $team->region,
          'max_team_members' => $team->team_size,
          'total_team_members' => $totalMembers + $managerCount,
          'team_is_private' => $team->team_is_private,
          'primary_game' => $team->primaryGame ? [
            'id' => $team->primaryGame->id,
            'name' => $team->primaryGame->title ?? null,
          ] : null,
          'created_at' => $team->created_at,
          'updated_at' => $team->updated_at,
          'is_manager' => $isManager,
          'is_member' => $isMember,
        ];
      });

      // Append presigned icon URLs via service
      $teams->setCollection(
        $this->teamsService->appendIconUrlToCollection($teams->getCollection())
      );

      return ApiResponse::success($teams, $this->translationService->getTranslationForApiResponse('teams_retrieved', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Teams Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id ?? null
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get paginated list of teams where user is manager or approved member
   */
  public function getMyTeams(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
      ]);

      // Get team IDs where user is a manager
      $managedTeamIds = TeamManager::where('user_id', $user->id)
        ->whereNull('deleted_at')
        ->pluck('team_id')
        ->toArray();

      // Get team IDs where user is an approved member (approved by admin OR manager)
      $memberTeamIds = TeamMember::where('user_id', $user->id)
        ->where(function ($query) {
          $query->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->pluck('team_id')
        ->toArray();

      // Combine and get unique team IDs
      $myTeamIds = array_unique(array_merge($managedTeamIds, $memberTeamIds));

      if (empty($myTeamIds)) {
        return ApiResponse::success([
          'data' => [],
          'current_page' => 1,
          'per_page' => $request->get('per_page', 20),
          'total' => 0,
          'last_page' => 1,
        ], $this->translationService->getTranslationForApiResponse('no_teams_found', 'messages'));
      }

      // Build query for teams
      $query = Team::with(['translations', 'primaryGame'])
        ->whereIn('id', $myTeamIds);

      // Apply search filter
      if ($request->filled('search')) {
        TranslationHelper::applySearch($query, $request->get('search'), ['team_name', 'team_description']);
      }

      // Pagination
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      $teams = $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);

      // Process each team to add member counts and required details
      $teams->getCollection()->transform(function ($team) use ($user, $managedTeamIds, $memberTeamIds) {
        // Apply translations
        $team->applyTranslations();

        // Count members approved by either admin OR manager
        $approvedMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        // Count managers (excluding soft-deleted)
        $totalManagers = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        // Total team members = managers + approved members
        $totalMembers = $approvedMembers + $totalManagers;

        // Calculate total points for the team
        $teamPoints = DB::table('teams_score_history')
          ->where('team_id', $team->id)
          ->where('status', 'active')
          ->selectRaw('
            COALESCE(SUM(
              CASE 
                WHEN type = "earn" THEN points_left 
                WHEN type = "redeem" THEN -points_used 
                ELSE 0 
              END
            ), 0) as total_points
          ')
          ->value('total_points') ?? 0;

        // Calculate victories (tournament wins + trophy wins)
        $tournamentWinsCount = TeamTournamentOwn::where('team_id', $team->id)->count();
        $trophyWinsCount = TeamTrophyOwn::where('team_id', $team->id)->count();
        $victories = $tournamentWinsCount + $trophyWinsCount;

        // Check user's role in this team
        $isManager = in_array($team->id, $managedTeamIds);
        $isMember = in_array($team->id, $memberTeamIds);

        return [
          'id' => $team->id,
          'team_name' => $team->team_name,
          'team_description' => $team->team_description,
          'icon' => $team->icon,
          'region' => $team->region,
          'max_team_members' => $team->team_size,
          'total_team_members' => $totalMembers,
          'total_members' => $totalMembers, // Alias for modal compatibility
          'max_members' => $team->team_size, // Alias for modal compatibility
          'points' => (int) $teamPoints,
          'victories' => $victories,
          'victory_count' => $victories, // Alias for modal compatibility
          'is_verified' => $team->is_team_verified_by_admin ?? false,
          'team_is_private' => $team->team_is_private,
          'is_manager' => $isManager,
          'is_member' => $isMember,
          'primary_game' => $team->primaryGame ? [
            'id' => $team->primaryGame->id,
            'name' => $team->primaryGame->title ?? null,
          ] : null,
          'created_at' => $team->created_at,
          'updated_at' => $team->updated_at,
        ];
      });

      // Append presigned icon URLs via service
      $teams->setCollection(
        $this->teamsService->appendIconUrlToCollection($teams->getCollection())
      );

      return ApiResponse::success($teams, $this->translationService->getTranslationForApiResponse('my_teams_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get My Teams Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get teams where user is a manager (for tournament registration)
   */
  public function getTeamsForTournament($identifier, Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
      ]);

      Log::info('Get Teams For Tournament', [
        'user_id' => $user->id,
        'request' => $request->all(),
      ]);

      // Get team IDs where user is a manager (excluding soft-deleted)
      $managedTeamIds = TeamManager::where('user_id', $user->id)
        ->whereNull('deleted_at')
        ->pluck('team_id')
        ->toArray();

      if (empty($managedTeamIds)) {
        return ApiResponse::success([
          'data' => [],
          'current_page' => 1,
          'per_page' => $request->get('per_page', 20),
          'total' => 0,
          'last_page' => 1,
        ], $this->translationService->getTranslationForApiResponse('no_teams_found', 'messages'));
      }

      // If tournament_id is provided, exclude teams already registered for that tournament
      if ($identifier) {
        $tournamentId = $identifier;

        // Get team IDs that are already registered for this tournament
        $alreadyRegisteredTeamIds = TeamsTournamentRegistration::where('tournament_id', $tournamentId)
          ->whereIn('team_id', $managedTeamIds)
          ->pluck('team_id')
          ->toArray();

        // Exclude already registered teams
        $managedTeamIds = array_diff($managedTeamIds, $alreadyRegisteredTeamIds);
      }

      if (empty($managedTeamIds)) {
        return ApiResponse::success([
          'data' => [],
          'current_page' => 1,
          'per_page' => $request->get('per_page', 20),
          'total' => 0,
          'last_page' => 1,
        ], $this->translationService->getTranslationForApiResponse('no_teams_found', 'messages'));
      }

      // Build query for teams (excluding soft-deleted teams)
      $query = Team::with(['translations', 'primaryGame'])
        ->whereIn('id', $managedTeamIds)
        ->whereNull('deleted_at');

      // Apply search filter
      if ($request->filled('search')) {
        TranslationHelper::applySearch($query, $request->get('search'), ['team_name', 'team_description']);
      }

      // Pagination
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      $teams = $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);

      // Process each team to add member counts and required details
      $teams->getCollection()->transform(function ($team) use ($user) {
        // Apply translations
        $team->applyTranslations();

        // Count members approved by either admin OR manager
        $approvedMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        // Count managers (excluding soft-deleted)
        $totalManagers = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        // Total team members = managers + approved members
        $totalMembers = $approvedMembers + $totalManagers;

        // Calculate total points for the team
        $teamPoints = DB::table('teams_score_history')
          ->where('team_id', $team->id)
          ->where('status', 'active')
          ->selectRaw('
            COALESCE(SUM(
              CASE 
                WHEN type = "earn" THEN points_left 
                WHEN type = "redeem" THEN -points_used 
                ELSE 0 
              END
            ), 0) as total_points
          ')
          ->value('total_points') ?? 0;

        // Calculate victories (tournament wins + trophy wins)
        $tournamentWinsCount = TeamTournamentOwn::where('team_id', $team->id)->count();
        $trophyWinsCount = TeamTrophyOwn::where('team_id', $team->id)->count();
        $victories = $tournamentWinsCount + $trophyWinsCount;

        return [
          'id' => $team->id,
          'team_name' => $team->team_name,
          'team_description' => $team->team_description,
          'icon' => $team->icon,
          'region' => $team->region,
          'max_team_members' => $team->team_size,
          'total_team_members' => $totalMembers,
          'total_members' => $totalMembers,
          'max_members' => $team->team_size,
          'points' => (int) $teamPoints,
          'victories' => $victories,
          'victory_count' => $victories,
          'is_verified' => $team->is_team_verified_by_admin ?? false,
          'team_is_private' => $team->team_is_private,
          'is_manager' => true, // User is always manager for these teams
          'primary_game' => $team->primaryGame ? [
            'id' => $team->primaryGame->id,
            'name' => $team->primaryGame->title ?? null,
          ] : null,
          'created_at' => $team->created_at,
          'updated_at' => $team->updated_at,
        ];
      });

      // Append presigned icon URLs via service
      $teams->setCollection(
        $this->teamsService->appendIconUrlToCollection($teams->getCollection())
      );

      return ApiResponse::success($teams, $this->translationService->getTranslationForApiResponse('teams_retrieved', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Teams For Tournament Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get invitations for the logged-in user with team information.
   *
   * Returns paginated list of invites from team_invites where user_id = auth user,
   * including team name, icon, max players and total players
   * (total players = total managers + total members approved by admin OR manager).
   */
  public function getMyInvitations(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate optional pagination params
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
      ]);

      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      // Fetch invites for this user with team relation
      $invites = TeamInvite::with(['team' => function ($query) {
        $query->with(['translations', 'primaryGame'])
          ->whereNull('deleted_at');
      }])
        ->where('user_id', $user->id)
        ->whereNull('deleted_at')
        ->orderByDesc('created_at')
        ->paginate($perPage, ['*'], 'page', $page);

      // Transform each invite with team details and player counts
      $transformed = $invites->getCollection()->map(function ($invite) {
        $team = $invite->team;

        if (!$team) {
          return null;
        }

        // Apply translations for team fields
        $team->applyTranslations();

        // Count approved members (approved by admin OR manager)
        $approvedMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        // Count active managers (excluding soft-deleted)
        $totalManagers = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        $totalPlayers = $approvedMembers + $totalManagers;

        // Build team payload and append presigned icon URL
        $teamPayload = [
          'id' => $team->id,
          'team_name' => $team->team_name,
          'icon' => $team->icon,
          'max_team_members' => $team->team_size,
          'total_managers' => $totalManagers,
          'total_approved_members' => $approvedMembers,
          'total_players' => $totalPlayers,
        ];

        $teamPayload = $this->teamsService->appendIconUrl($teamPayload);

        return [
          'invite_id' => $invite->id,
          'team_id' => $team->id,
          'invited_at' => $invite->created_at,
          'team' => $teamPayload,
        ];
      })->filter()->values();

      $invites->setCollection($transformed);

      return ApiResponse::success(
        $invites,
        $this->translationService->getTranslationForApiResponse('teams_retrieved', 'messages')
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get My Invitations Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all team invites sent by the logged-in user (as manager).
   * 
   * Returns paginated list of invites sent by the manager,
   * including invited user information and team information.
   */
  public function getSentTeamInvites(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate optional pagination params
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'team_id' => 'sometimes|uuid|exists:teams,id', // Optional filter by team
      ]);

      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);
      $teamIdFilter = $request->get('team_id');

      // Build query for team invites sent by this manager
      $query = TeamInvite::with([
        'user:id,name,email,username,avatar,is_verified,reward_points',
        'team' => function ($q) {
          $q->select('id', 'team_name', 'icon', 'slug', 'team_size')
            ->whereNull('deleted_at');
        }
      ])
        ->where('manager_id', $user->id)
        ->whereNull('deleted_at')
        ->orderByDesc('created_at');

      // Optional filter by team_id
      if ($teamIdFilter) {
        // Verify user is manager of this team
        if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamIdFilter)) {
          return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
        }
        $query->where('team_id', $teamIdFilter);
      }

      $invites = $query->paginate($perPage, ['*'], 'page', $page);

      // Transform each invite with user and team details
      $transformed = $invites->getCollection()->map(function ($invite) {
        $invitedUser = $invite->user;
        $team = $invite->team;

        if (!$team) {
          return null;
        }

        // Count approved members (approved by admin OR manager)
        $approvedMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        // Count active managers (excluding soft-deleted)
        $totalManagers = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        $totalPlayers = $approvedMembers + $totalManagers;

        // Build team payload and append presigned icon URL
        $teamPayload = [
          'id' => $team->id,
          'slug' => $team->slug,
          'team_name' => $team->team_name,
          'icon' => $team->icon,
          'max_team_members' => $team->team_size,
          'total_managers' => $totalManagers,
          'total_approved_members' => $approvedMembers,
          'total_players' => $totalPlayers,
        ];

        $teamPayload = $this->teamsService->appendIconUrl($teamPayload);

        // Build user payload and append presigned avatar URL
        $userPayload = null;
        if ($invitedUser) {
          $userPayload = [
            'id' => $invitedUser->id,
            'name' => $invitedUser->name,
            'email' => $invitedUser->email,
            'username' => $invitedUser->username,
            'avatar' => $invitedUser->avatar,
            'is_verified' => $invitedUser->is_verified ?? false,
            'points' => $invitedUser->reward_points ?? 0,
          ];
          $userPayload = $this->teamsService->appendAvatarUrl($userPayload);
        }

        return [
          'invite_id' => $invite->id,
          'team_id' => $team->id,
          'user_id' => $invitedUser ? $invitedUser->id : null,
          'invited_at' => $invite->created_at,
          'team' => $teamPayload,
          'user' => $userPayload,
        ];
      })->filter()->values();

      $invites->setCollection($transformed);

      return ApiResponse::success(
        $invites,
        $this->translationService->getTranslationForApiResponse('teams_retrieved', 'messages')
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Sent Team Invites Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Accept a team invitation for the logged-in user.
   *
   * - Validates invite_id
   * - Ensures invite belongs to logged-in user
   * - Creates a TeamMember record for that team
   * - Deletes the invite entry
   */
  public function acceptInvitation(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'invite_id' => 'required|uuid|exists:team_invites,id',
      ]);

      // Find invite for this user
      $invite = TeamInvite::where('id', $validated['invite_id'])
        ->where('user_id', $user->id)
        ->first();

      if (!$invite) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('invitation_not_found', 'messages') ?? 'Invitation not found.',
          404
        );
      }

      $teamId = $invite->team_id;

      // Ensure team exists
      $team = Team::find($teamId);
      if (!$team) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
      }

      // Prevent duplicate membership (either as manager or member)
      $isManager = TeamManager::where('team_id', $teamId)
        ->where('user_id', $user->id)
        ->whereNull('deleted_at')
        ->exists();

      $isMember = TeamMember::where('team_id', $teamId)
        ->where('user_id', $user->id)
        ->exists();

      if ($isManager || $isMember) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('join_request_already_exists', 'messages'),
          409
        );
      }

      DB::beginTransaction();

      // Create team member entry; treat invite acceptance as manager-approved
      $member = TeamMember::create([
        'id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'user_id' => $user->id,
        'is_admin_approved' => false,
        'is_manager_approved' => true,
      ]);

      // Delete invite record
      $invite->delete();

      DB::commit();

      return ApiResponse::success(
        $member,
        $this->translationService->getTranslationForApiResponse('join_request_approved', 'messages') ?? 'Invitation accepted successfully.'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      DB::rollBack();
      Log::error('Accept Invitation Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'invite_id' => $request->input('invite_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Reject a team invitation for the logged-in user.
   *
   * - Validates invite_id
   * - Ensures invite belongs to logged-in user
   * - Deletes the invite entry (no team membership created)
   */
  public function rejectInvitation(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'invite_id' => 'required|uuid|exists:team_invites,id',
      ]);

      // Find invite for this user
      $invite = TeamInvite::where('id', $validated['invite_id'])
        ->where('user_id', $user->id)
        ->first();

      if (!$invite) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('invitation_not_found', 'messages') ?? 'Invitation not found.',
          404
        );
      }

      // Simply delete the invite record
      $invite->delete();

      return ApiResponse::success(
        null,
        $this->translationService->getTranslationForApiResponse('join_request_rejected', 'messages') ?? 'Invitation rejected successfully.'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Reject Invitation Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'invite_id' => $request->input('invite_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get teams statistics
   * Returns: total teams, admin verified teams, total members
   */
  public function getTeamsStats(Request $request)
  {
    try {
      // 1. Total teams (excluding soft deleted)
      $totalTeams = Team::whereNull('deleted_at')->count();

      // 2. Admin verified teams (teams marked as verified by admin flag on teams table)
      $adminVerifiedTeams = Team::where('is_team_verified_by_admin', true)
        ->whereNull('deleted_at')
        ->count();

      // 3. Total members across all teams (approved members: both is_admin_approved and is_manager_approved = true)
      $totalMembers = TeamMember::where('is_admin_approved', true)
        ->where('is_manager_approved', true)
        ->count();

      $stats = [
        'total_teams' => $totalTeams,
        'admin_verified_teams' => $adminVerifiedTeams,
        'total_members' => $totalMembers,
      ];

      return ApiResponse::success($stats, $this->translationService->getTranslationForApiResponse('teams_stats_fetched', 'messages'));
    } catch (\Exception $e) {
      Log::error('Get Teams Stats Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString()
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get paginated list of teams that the logged-in user follows
   */
  public function getMyFollowedTeams(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:100',
        'page' => 'sometimes|integer|min:1',
        'search' => 'sometimes|string|max:255',
      ]);

      // Get team IDs that user follows
      $followedTeamIds = TeamFollow::where('user_id', $user->id)
        ->pluck('team_id')
        ->toArray();

      if (empty($followedTeamIds)) {
        return ApiResponse::success([
          'data' => [],
          'current_page' => 1,
          'per_page' => $request->get('per_page', 20),
          'total' => 0,
          'last_page' => 1,
        ], $this->translationService->getTranslationForApiResponse('no_teams_found', 'messages'));
      }

      // Build query for followed teams
      $query = Team::with(['translations', 'primaryGame'])
        ->whereIn('id', $followedTeamIds)
        ->whereNull('deleted_at');

      // Apply search filter
      if ($request->filled('search')) {
        TranslationHelper::applySearch($query, $request->get('search'), ['team_name', 'team_description']);
      }

      // Pagination
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);

      $teams = $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);

      // Process each team to add member counts and required details
      $teams->getCollection()->transform(function ($team) {
        // Apply translations
        $team->applyTranslations();

        // Count members approved by either admin OR manager
        $approvedMembers = TeamMember::where('team_id', $team->id)
          ->where(function ($query) {
            $query->where('is_admin_approved', true)
              ->orWhere('is_manager_approved', true);
          })
          ->count();

        // Count total managers (excluding soft-deleted)
        $totalManagers = TeamManager::where('team_id', $team->id)
          ->whereNull('deleted_at')
          ->count();

        // Total team members = managers + approved members
        $totalMembers = $approvedMembers + $totalManagers;

        // Count total followers
        $totalFollowers = TeamFollow::where('team_id', $team->id)->count();

        return [
          'id' => $team->id,
          'slug' => $team->slug,
          'team_name' => $team->team_name,
          'team_description' => $team->team_description,
          'icon' => $team->icon,
          'region' => $team->region,
          'max_team_members' => $team->team_size,
          'total_team_members' => $totalMembers,
          'total_managers' => $totalManagers,
          'total_followers' => $totalFollowers,
          'team_is_private' => $team->team_is_private,
          'is_team_verified_by_admin' => $team->is_team_verified_by_admin,
          'is_active' => $team->is_active,
          'primary_game' => $team->primaryGame ? [
            'id' => $team->primaryGame->id,
            'name' => $team->primaryGame->title ?? null,
          ] : null,
          'created_at' => $team->created_at,
          'updated_at' => $team->updated_at,
        ];
      });

      // Append presigned icon URLs via service
      $teams->setCollection(
        $this->teamsService->appendIconUrlToCollection($teams->getCollection())
      );

      return ApiResponse::success($teams, $this->translationService->getTranslationForApiResponse('followed_teams_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get My Followed Teams Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all games (id, name, translations) excluding admin-only statuses
   */
  public function getGamesLite()
  {
    try {
      $excludedStatusIds = Status::whereIn('name', [
        'Admin Approval Required',
        'Under Review',
        'Rejected',
      ])->pluck('id');

      $games = Game::with('translations')
        ->select('id', 'title', 'status_id')
        ->when($excludedStatusIds->isNotEmpty(), function ($query) use ($excludedStatusIds) {
          $query->whereNotIn('status_id', $excludedStatusIds);
        })
        ->orderBy('title', 'asc')
        ->get()
        ->each->applyTranslations();

      $payload = $games->map(function ($game) {
        return [
          'id' => $game->id,
          'name' => $game->title,
          'translations' => $game->translations,
        ];
      });

      return ApiResponse::success($payload, $this->translationService->getTranslationForApiResponse('games_fetched', 'messages'));
    } catch (\Exception $e) {
      Log::error('Get Games Lite Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get a team by ID or slug (public)
   */
  public function showByIdOrSlug(Request $request, string $identifier)
  {
    try {
      // Get authenticated user ID if available (route is public but can be accessed by authenticated users)
      $userId = auth('sanctum')->check() ? auth('sanctum')->id() : null;

      $response = $this->teamsService->getTeamByIdOrSlug($identifier, $userId);

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('team_retrieved', 'messages'));
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
    } catch (\Exception $e) {
      Log::error('Show Team By Id/Slug Error: ' . $e->getMessage(), [
        'identifier' => $identifier,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Check if user follows a team and if join request has been sent
   * Supports both team_id (UUID) and team_slug
   * 
   * @param Request $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function checkTeamFollowAndJoinStatus(Request $request)
  {
    try {
      // Validate required parameters - team_id can be UUID or slug
      $request->validate([
        'team_id' => 'required|string', // Accepts both UUID and slug
        'user_id' => 'required|uuid|exists:users,id',
      ]);

      $userId = $request->input('user_id');
      $teamIdentifier = $request->input('team_id');

      // Find team by ID or slug
      $team = Str::isUuid($teamIdentifier)
        ? Team::where('id', $teamIdentifier)->first()
        : Team::where('slug', $teamIdentifier)->first();

      if (!$team) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found', 404);
      }

      $teamId = $team->id;

      // Check if user follows the team
      $isFollowed = TeamFollow::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->exists();

      // Check if user has sent a join request (exists in team_members table OR team_managers table)
      $isJoinSentAsMember = TeamMember::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->exists();

      $isJoinSentAsManager = TeamManager::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->exists();

      $isJoinSent = $isJoinSentAsMember || $isJoinSentAsManager;

      $response = [
        'is_followed' => (bool) $isFollowed,
        'is_join_sent' => (bool) $isJoinSent,
      ];

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('team_status_checked', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422);
    } catch (\Exception $e) {
      Log::error('Check Team Follow and Join Status Error: ' . $e->getMessage(), [
        'team_id' => $request->input('team_id'),
        'user_id' => $request->input('user_id'),
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get pending join requests for a specific team
   * Returns TeamMember records where is_admin_approved = false AND is_manager_approved = false
   * 
   * @param Request $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function getPendingJoinRequestsByTeamId(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate team_id parameter
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');

      // Check if the user is a manager of this team using service
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Get pending join requests using service
      $result = $this->teamsService->getPendingJoinRequestsByTeamId($teamId);

      return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('pending_requests_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Pending Join Requests By Team ID Error: ' . $e->getMessage(), [
        'team_id' => $request->input('team_id'),
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get all dispute statuses
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getDisputeStatuses(Request $request)
  {
    try {
      $statuses = $this->teamsService->getDisputeStatuses();
      return ApiResponse::success($statuses, $this->translationService->getTranslationForApiResponse('dispute_statuses_fetched', 'messages'));
    } catch (\Exception $e) {
      Log::error('Get Dispute Statuses Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get disputes for a team
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getDisputes(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');
      $disputes = $this->teamsService->getDisputesByTeamId($teamId);

      return ApiResponse::success($disputes, $this->translationService->getTranslationForApiResponse('disputes_fetched', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Disputes Error: ' . $e->getMessage(), [
        'team_id' => $request->input('team_id'),
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Create a new dispute
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function createDispute(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'subject' => 'required|string|max:255',
        'description' => 'nullable|string',
        'status_id' => 'required|uuid|exists:team_dispute_statuses,id',
      ]);

      $data = [
        'team_id' => $request->input('team_id'),
        'reported_by' => $user->id,
        'subject' => $request->input('subject'),
        'description' => $request->input('description'),
        'status_id' => $request->input('status_id'),
        'state' => 'open',
      ];

      $dispute = $this->teamsService->createDispute($data);

      return ApiResponse::success($dispute, $this->translationService->getTranslationForApiResponse('dispute_created', 'messages'));
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Create Dispute Error: ' . $e->getMessage(), [
        'team_id' => $request->input('team_id'),
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get dispute by ID
   *
   * @param string $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function getDisputeById(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      $dispute = $this->teamsService->getDisputeById($id);

      return ApiResponse::success($dispute, $this->translationService->getTranslationForApiResponse('dispute_fetched', 'messages'));
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('dispute_not_found', 'messages'), 404);
    } catch (\Exception $e) {
      Log::error('Get Dispute By ID Error: ' . $e->getMessage(), [
        'dispute_id' => $id,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Update dispute
   *
   * @param string $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateDispute(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      $request->validate([
        'subject' => 'sometimes|string|max:255',
        'description' => 'nullable|string',
        'status_id' => 'sometimes|uuid|exists:team_dispute_statuses,id',
        'state' => 'sometimes|in:open,closed',
      ]);

      $data = $request->only(['subject', 'description', 'status_id', 'state']);

      $dispute = $this->teamsService->updateDispute($id, $data);

      return ApiResponse::success($dispute, $this->translationService->getTranslationForApiResponse('dispute_updated', 'messages'));
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('dispute_not_found', 'messages'), 404);
    } catch (ValidationException $e) {
      return ApiResponse::error($e->getMessage(), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Update Dispute Error: ' . $e->getMessage(), [
        'dispute_id' => $id,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Delete dispute
   *
   * @param string $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function deleteDispute(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      $this->teamsService->deleteDispute($id);

      return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('dispute_deleted', 'messages'));
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('dispute_not_found', 'messages'), 404);
    } catch (\Exception $e) {
      Log::error('Delete Dispute Error: ' . $e->getMessage(), [
        'dispute_id' => $id,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get teams leaderboard (paginated)
   * Returns top 50 teams ranked by points from cache
   */
  public function getTeamsLeaderboard(Request $request)
  {
    try {
      // Validate query parameters
      $request->validate([
        'per_page' => 'sometimes|integer|min:1|max:50',
        'page' => 'sometimes|integer|min:1',
      ]);

      // Get leaderboard data from cache
      $cacheKey = 'teams_leaderboard_top_50';
      $leaderboardData = Cache::get($cacheKey, []);

      if (empty($leaderboardData)) {
        return ApiResponse::success([
          'data' => [],
          'current_page' => 1,
          'per_page' => $request->get('per_page', 20),
          'total' => 0,
          'last_page' => 1,
          'from' => null,
          'to' => null,
        ], $this->translationService->getTranslationForApiResponse('leaderboard_not_available', 'messages') ?? 'Leaderboard data not available. Please run teams:leaderboard command.');
      }

      // Pagination parameters
      $perPage = (int) $request->get('per_page', 20);
      $page = (int) $request->get('page', 1);
      $total = count($leaderboardData);
      $lastPage = max(1, (int) ceil($total / $perPage));

      // Ensure page is within valid range
      $page = min($page, $lastPage);
      $page = max(1, $page);

      // Calculate pagination
      $offset = ($page - 1) * $perPage;
      $paginatedData = array_slice($leaderboardData, $offset, $perPage);

      // Process icon URLs for each team
      $processedData = collect($paginatedData)->map(function ($team) {
        $teamData = $team;
        // Use appendIconUrl to get presigned URL and add it as icon_url
        $teamWithIcon = $this->teamsService->appendIconUrl($teamData);
        // Copy the icon (which is now presigned URL) to icon_url
        $teamData['icon_url'] = $teamWithIcon['icon'] ?? null;
        return $teamData;
      })->toArray();

      // Format response similar to Laravel paginator
      $response = [
        'data' => $processedData,
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => $lastPage,
        'from' => $total > 0 ? $offset + 1 : null,
        'to' => $total > 0 ? min($offset + $perPage, $total) : null,
      ];

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('leaderboard_retrieved', 'messages') ?? 'Teams leaderboard retrieved successfully');
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Teams Leaderboard Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get team info by team ID
   * Returns comprehensive team information including rank, players, main game, victories, founding date, and total points
   */
  public function getTeamInfo(Request $request, string $identifier)
  {
    try {
      // Find team by ID or slug with game images and translations
      $team = Str::isUuid($identifier)
        ? Team::with([
          'primaryGame:id,title,tagline',
          'primaryGame.images:id,game_id,image_path,is_primary',
          'primaryGame.translations'
        ])->where('id', $identifier)->first()
        : Team::with([
          'primaryGame:id,title,tagline',
          'primaryGame.images:id,game_id,image_path,is_primary',
          'primaryGame.translations'
        ])->where('slug', $identifier)->first();

      if (!$team) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found',
          404
        );
      }

      $teamId = $team->id;

      // Count approved members (approved by either admin OR manager)
      $approvedMembers = TeamMember::where('team_id', $teamId)
        ->where(function ($query) {
          $query->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->count();

      // Count managers (excluding soft-deleted)
      $totalManagers = TeamManager::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->count();

      // Total team players = managers + approved members
      $totalTeamPlayers = $approvedMembers + $totalManagers;

      // Calculate total points for the team
      $teamPoints = DB::table('teams_score_history')
        ->where('team_id', $teamId)
        ->where('status', 'active')
        ->selectRaw('
          COALESCE(SUM(
            CASE 
              WHEN type = "earn" THEN points_left 
              WHEN type = "redeem" THEN -points_used 
              ELSE 0 
            END
          ), 0) as total_points
        ')
        ->value('total_points') ?? 0;

      // Get rank from leaderboard cache or calculate it
      $cacheKey = 'teams_leaderboard_top_50';
      $leaderboardData = Cache::get($cacheKey, []);
      $rank = null;
      $inTop50 = false;

      if (!empty($leaderboardData)) {
        // Find the team in the leaderboard
        $teamData = collect($leaderboardData)->firstWhere('team_id', $teamId);
        if ($teamData) {
          $rank = $teamData['rank'];
          $inTop50 = true;
        }
      }

      // If not in top 50, calculate rank from all teams
      if ($rank === null) {
        // Get all teams with their calculated points (including teams with 0 points)
        $allTeamsWithPoints = DB::table('teams')
          ->leftJoin('teams_score_history', function ($join) {
            $join->on('teams.id', '=', 'teams_score_history.team_id')
              ->where('teams_score_history.status', '=', 'active');
          })
          ->whereNull('teams.deleted_at')
          ->select('teams.id', 'teams.team_name')
          ->selectRaw('
            COALESCE(SUM(
              CASE 
                WHEN teams_score_history.type = "earn" 
                THEN teams_score_history.points_left 
                WHEN teams_score_history.type = "redeem" 
                THEN -teams_score_history.points_used 
                ELSE 0 
              END
            ), 0) as total_points
          ')
          ->groupBy('teams.id', 'teams.team_name')
          ->get();

        // Count teams with more points, or same points but alphabetically before
        $rank = 1;
        foreach ($allTeamsWithPoints as $t) {
          $tPoints = (int) $t->total_points;
          if ($tPoints > $teamPoints) {
            $rank++;
          } elseif ($tPoints == $teamPoints && strcasecmp($t->team_name, $team->team_name) < 0) {
            $rank++;
          }
        }
      }

      // Count tournaments won by the team
      $tournamentWinsCount = TeamTournamentOwn::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->count();

      // Count trophies won by the team
      $trophyWinsCount = TeamTrophyOwn::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->count();

      // Generate random victories (placeholder for now)
      $victories = rand(0, 100);

      // Prepare main_game data with images and tagline
      $mainGame = null;
      if ($team->primaryGame) {
        // Apply translations to the game
        $game = TranslationHelper::applyToModels($team->primaryGame);

        // Get primary image or first image
        $primaryImage = $game->images->where('is_primary', true)->first();
        if (!$primaryImage && $game->images->isNotEmpty()) {
          $primaryImage = $game->images->first();
        }

        // Generate presigned URL for the image
        $imageUrl = null;
        if ($primaryImage) {
          try {
            $imageUrl = $this->storage->presignedDownloadUrl(
              $primaryImage->image_path,
              config('app.aws_temp_url_expires')
            );
          } catch (\Throwable $e) {
            $imageUrl = null;
          }
        }

        // Prepare images array (all images with presigned URLs)
        $images = [];
        foreach ($game->images as $image) {
          try {
            $images[] = [
              'id' => $image->id,
              'image_path' => $image->image_path,
              'image_url' => $this->storage->presignedDownloadUrl(
                $image->image_path,
                config('app.aws_temp_url_expires')
              ),
              'is_primary' => $image->is_primary ?? false,
            ];
          } catch (\Throwable $e) {
            // Skip images that fail to generate presigned URL
          }
        }

        $mainGame = [
          'id' => $game->id,
          'name' => $game->title ?? null,
          'tagline' => $game->tagline ?? null,
          'image' => $imageUrl, // Primary or first image URL
          'images' => $images, // All images array
        ];
      }

      // Prepare response
      $response = [
        'team_id' => $teamId,
        'total_team_players' => $totalTeamPlayers,
        'rank' => $rank,
        'main_game' => $mainGame,
        'victories' => $victories,
        'founding_date' => $team->created_at ? $team->created_at->format('Y-m-d') : null,
        'total_points' => (int) $teamPoints,
        'tournament_wins_count' => $tournamentWinsCount,
        'trophy_wins_count' => $trophyWinsCount,
      ];

      return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('team_info_retrieved', 'messages') ?? 'Team info retrieved successfully');
    } catch (\Exception $e) {
      Log::error('Get Team Info Error: ' . $e->getMessage(), [
        'identifier' => $identifier,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get team notes for a specific team
   * Requires team_id query parameter
   */
  public function getTeamNotes(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate team_id parameter
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');

      // Check if the user is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Get notes for this team with creator info
      $notes = TeamNote::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->with(['creator' => function ($query) {
          $query->select('id', 'name', 'email', 'username');
        }])
        ->orderByDesc('created_at')
        ->get();

      // Format the response
      $formattedNotes = $notes->map(function ($note) {
        return [
          'id' => $note->id,
          'title' => $note->title,
          'description' => $note->description,
          'type' => $note->type,
          'created_by' => $note->creator ? $note->creator->name : 'Unknown',
          'created_at' => $note->created_at,
          'date_time' => $note->created_at ? $note->created_at->diffForHumans() : null,
          'category' => [
            'label' => $note->type,
          ],
        ];
      });

      return ApiResponse::success($formattedNotes, $this->translationService->getTranslationForApiResponse('notes_fetched', 'messages') ?? 'Notes fetched successfully');
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Team Notes Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'team_id' => $request->input('team_id'),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Create a team note
   * Requires team_id, title, description, type in body
   */
  public function createTeamNote(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'title' => 'required|string|max:255',
        'description' => 'nullable|string',
        'type' => 'required|in:Strategy,Roster,General',
      ]);

      $teamId = $validated['team_id'];

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Create note
      $note = TeamNote::create([
        'id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'created_by' => $user->id,
        'title' => $validated['title'],
        'description' => $validated['description'] ?? null,
        'type' => $validated['type'],
      ]);

      // Load creator relationship
      $note->load(['creator' => function ($query) {
        $query->select('id', 'name', 'email', 'username');
      }]);

      $formattedNote = [
        'id' => $note->id,
        'title' => $note->title,
        'description' => $note->description,
        'type' => $note->type,
        'created_by' => $note->creator ? $note->creator->name : 'Unknown',
        'created_at' => $note->created_at,
        'date_time' => $note->created_at ? $note->created_at->diffForHumans() : null,
        'category' => [
          'label' => $note->type,
        ],
      ];

      return ApiResponse::success(
        $formattedNote,
        $this->translationService->getTranslationForApiResponse('note_created', 'messages') ?? 'Note created successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Create Team Note Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id ?? null,
        'team_id' => $request->input('team_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Update a team note
   * Requires note id in URL, title, description, type in body
   */
  public function updateTeamNote(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'title' => 'sometimes|string|max:255',
        'description' => 'nullable|string',
        'type' => 'sometimes|in:Strategy,Roster,General',
      ]);

      // Find note
      $note = TeamNote::where('id', $id)
        ->whereNull('deleted_at')
        ->first();

      if (!$note) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('note_not_found', 'messages') ?? 'Note not found.',
          404
        );
      }

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $note->team_id)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Update note
      $note->update($validated);

      // Load creator relationship
      $note->load(['creator' => function ($query) {
        $query->select('id', 'name', 'email', 'username');
      }]);

      $formattedNote = [
        'id' => $note->id,
        'title' => $note->title,
        'description' => $note->description,
        'type' => $note->type,
        'created_by' => $note->creator ? $note->creator->name : 'Unknown',
        'created_at' => $note->created_at,
        'date_time' => $note->created_at ? $note->created_at->diffForHumans() : null,
        'category' => [
          'label' => $note->type,
        ],
      ];

      return ApiResponse::success(
        $formattedNote,
        $this->translationService->getTranslationForApiResponse('note_updated', 'messages') ?? 'Note updated successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Update Team Note Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'note_id' => $id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Delete a team note (soft delete)
   * Requires note id in URL
   */
  public function deleteTeamNote(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Find note
      $note = TeamNote::where('id', $id)
        ->whereNull('deleted_at')
        ->first();

      if (!$note) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('note_not_found', 'messages') ?? 'Note not found.',
          404
        );
      }

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $note->team_id)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Soft delete note
      $note->delete();

      return ApiResponse::success(
        null,
        $this->translationService->getTranslationForApiResponse('note_deleted', 'messages') ?? 'Note deleted successfully'
      );
    } catch (\Exception $e) {
      Log::error('Delete Team Note Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'note_id' => $id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get team members and managers for a team
   * Shows "You" for the logged-in user instead of their name
   * Requires team_id query parameter
   */
  public function getTeamMembersAndManagers(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate team_id parameter
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');

      // Get approved members (either admin or manager approved)
      $members = TeamMember::where('team_id', $teamId)
        ->where(function ($q) {
          $q->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->with(['user' => function ($query) {
          $query->select('id', 'name', 'email', 'username', 'avatar', 'is_verified');
        }])
        ->orderBy('created_at', 'desc')
        ->get()
        ->map(function ($member) use ($user) {
          return [
            'id' => $member->id,
            'user_id' => $member->user_id,
            'name' => $member->user_id === $user->id ? 'You' : ($member->user->name ?? 'Unknown'),
            'email' => $member->user->email ?? null,
            'username' => $member->user->username ?? null,
            'avatar' => $member->user->avatar ?? null,
            'is_verified' => $member->user->is_verified ?? false,
            'is_admin_approved' => $member->is_admin_approved,
            'is_manager_approved' => $member->is_manager_approved,
            'joined_at' => $member->created_at,
            'role' => 'member',
          ];
        });

      // Get managers
      $managers = TeamManager::where('team_id', $teamId)
        ->with(['user' => function ($query) {
          $query->select('id', 'name', 'email', 'username', 'avatar', 'is_verified');
        }])
        ->orderBy('created_at', 'desc')
        ->get()
        ->map(function ($manager) use ($user) {
          return [
            'id' => $manager->id,
            'user_id' => $manager->user_id,
            'name' => $manager->user_id === $user->id ? 'You' : ($manager->user->name ?? 'Unknown'),
            'email' => $manager->user->email ?? null,
            'username' => $manager->user->username ?? null,
            'avatar' => $manager->user->avatar ?? null,
            'is_verified' => $manager->user->is_verified ?? false,
            'is_admin_approved' => $manager->is_admin_approved,
            'is_active' => $manager->is_active,
            'created_at' => $manager->created_at,
            'role' => 'manager',
          ];
        });

      // Combine and sort by created_at
      $allMembers = $members->concat($managers)->sortByDesc(function ($item) {
        return $item['role'] === 'manager' ? $item['created_at'] : $item['joined_at'] ?? $item['created_at'];
      })->values();

      return ApiResponse::success(
        $allMembers,
        $this->translationService->getTranslationForApiResponse('team_members_retrieved', 'messages') ?? 'Team members and managers retrieved successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Team Members and Managers Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'team_id' => $request->input('team_id'),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Remove a user from team members
   * Requires team_id and user_id in body
   */
  public function removeTeamMember(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'user_id' => 'required|uuid|exists:users,id',
      ]);

      $teamId = $validated['team_id'];
      $userId = $validated['user_id'];

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Find the team member
      $teamMember = TeamMember::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->first();

      if (!$teamMember) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('team_member_not_found', 'messages') ?? 'Team member not found.',
          404
        );
      }

      // Prevent removing yourself if you're the only manager
      $isManager = TeamManager::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->exists();

      if ($isManager) {
        $totalManagers = TeamManager::where('team_id', $teamId)->count();
        if ($totalManagers <= 1) {
          return ApiResponse::error(
            $this->translationService->getTranslationForApiResponse('cannot_remove_last_manager', 'messages') ?? 'Cannot remove the last manager of the team.',
            400
          );
        }
      }

      // Delete the team member record
      $teamMember->delete();

      return ApiResponse::success(
        null,
        $this->translationService->getTranslationForApiResponse('team_member_removed', 'messages') ?? 'Team member removed successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Remove Team Member Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'team_id' => $request->input('team_id'),
        'remove_user_id' => $request->input('user_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get tournaments owned by a team (by team ID or slug)
   * 
   * @param Request $request
   * @param string $identifier Team ID (UUID) or slug
   * @return \Illuminate\Http\JsonResponse
   */
  public function getTeamTournaments(Request $request, string $identifier)
  {
    try {
      // Find team by ID or slug
      $team = Str::isUuid($identifier)
        ? Team::where('id', $identifier)->firstOrFail()
        : Team::where('slug', $identifier)->firstOrFail();

      // Get tournaments owned by this team
      $teamTournaments = TeamTournamentOwn::where('team_id', $team->id)
        ->with([
          'tournament' => function ($query) {
            $query->with([
              'translations',
              'images.translations',
              'rules.translations',
              'game.translations',
              'categories.translations',
              'registrationSteps.translations',
              'formats.translations',
              'faqs.translations',
              'tags',
              'tournament_status'
            ]);
          }
        ])
        ->orderBy('won_date', 'desc')
        ->get();

      // Format the response
      $tournaments = $teamTournaments->map(function ($teamTournament) {
        $tournament = $teamTournament->tournament;

        if (!$tournament) {
          return null;
        }

        // Apply translations
        $tournament = TranslationHelper::applyToModels($tournament);

        // Add presigned URLs for tournament images
        if ($tournament->images) {
          foreach ($tournament->images as $image) {
            try {
              $image->image_url = $this->storage->presignedDownloadUrl(
                $image->image_path,
                config('app.aws_temp_url_expires')
              );
            } catch (\Throwable $e) {
              Log::warning("Temp URL generation failed for image {$image->id}: " . $e->getMessage());
              $image->image_url = null;
            }
          }
        }

        // Add organizer avatar presigned URL if exists
        if (!empty($tournament->organizer_avatar)) {
          try {
            $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl(
              $tournament->organizer_avatar,
              config('app.aws_temp_url_expires')
            );
          } catch (\Throwable $e) {
            Log::warning("Temp URL generation failed for organizer avatar: " . $e->getMessage());
            $tournament->organizer_avatar_url = null;
          }
        }

        // Add date fields and calculated status to tournament
        $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
        $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
        $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
        $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

        // Add tournament ownership details
        return [
          'tournament' => $tournament,
          'won_date' => $teamTournament->won_date,
          'position' => $teamTournament->position,
          'prize_amount' => $teamTournament->prize_amount,
          'prize_currency' => $teamTournament->prize_currency,
          'notes' => $teamTournament->notes,
        ];
      })->filter(); // Remove null entries

      return ApiResponse::success(
        $tournaments->values(),
        $this->translationService->getTranslationForApiResponse('team_tournaments_retrieved', 'messages') ?? 'Team tournaments retrieved successfully'
      );
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
    } catch (\Exception $e) {
      Log::error('Get Team Tournaments Error: ' . $e->getMessage(), [
        'identifier' => $identifier,
        'trace' => $e->getTraceAsString(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get team announcements
   * Requires team_id query parameter
   * Accessible to team members and managers
   */
  public function getTeamAnnouncements(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate team_id parameter
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->input('team_id');

      // Check if user is a manager or member of this team
      $isManager = $this->teamsService->isUserManagerOfTeam($user->id, $teamId);
      $isMember = TeamMember::where('team_id', $teamId)
        ->where('user_id', $user->id)
        ->where(function ($query) {
          $query->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->exists();

      if (!$isManager && !$isMember) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_member', 'messages') ?? 'You are not a member of this team', 403);
      }

      // Get announcements for this team with creator info
      $announcements = TeamAnnouncement::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->with(['creator' => function ($query) {
          $query->select('id', 'name', 'email', 'username');
        }])
        ->orderByDesc('created_at')
        ->get();

      // Format the response
      $formattedAnnouncements = $announcements->map(function ($announcement) {
        return [
          'id' => $announcement->id,
          'title' => $announcement->title,
          'description' => $announcement->description,
          'created_by' => $announcement->creator ? $announcement->creator->name : 'Unknown',
          'created_at' => $announcement->created_at,
          'date_time' => $announcement->created_at ? $announcement->created_at->diffForHumans() : null,
        ];
      });

      return ApiResponse::success($formattedAnnouncements, $this->translationService->getTranslationForApiResponse('announcements_fetched', 'messages') ?? 'Announcements fetched successfully');
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Team Announcements Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'team_id' => $request->input('team_id'),
        'user_id' => $request->user('sanctum')?->id
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Create a team announcement
   * Requires team_id, title, description in body
   */
  public function createTeamAnnouncement(Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
        'title' => 'required|string|max:255',
        'description' => 'nullable|string',
      ]);

      $teamId = $validated['team_id'];

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Create announcement
      $announcement = TeamAnnouncement::create([
        'id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'created_by' => $user->id,
        'title' => $validated['title'],
        'description' => $validated['description'] ?? null,
      ]);

      // Load creator relationship
      $announcement->load(['creator' => function ($query) {
        $query->select('id', 'name', 'email', 'username');
      }]);

      $formattedAnnouncement = [
        'id' => $announcement->id,
        'title' => $announcement->title,
        'description' => $announcement->description,
        'created_by' => $announcement->creator ? $announcement->creator->name : 'Unknown',
        'created_at' => $announcement->created_at,
        'date_time' => $announcement->created_at ? $announcement->created_at->diffForHumans() : null,
      ];

      return ApiResponse::success(
        $formattedAnnouncement,
        $this->translationService->getTranslationForApiResponse('announcement_created', 'messages') ?? 'Announcement created successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Create Team Announcement Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id ?? null,
        'team_id' => $request->input('team_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Update a team announcement
   * Requires announcement id in URL, title, description in body
   */
  public function updateTeamAnnouncement(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Validate incoming data
      $validated = $request->validate([
        'title' => 'sometimes|string|max:255',
        'description' => 'nullable|string',
      ]);

      // Find announcement
      $announcement = TeamAnnouncement::where('id', $id)
        ->whereNull('deleted_at')
        ->first();

      if (!$announcement) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('announcement_not_found', 'messages') ?? 'Announcement not found.',
          404
        );
      }

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $announcement->team_id)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Update announcement
      $announcement->update($validated);

      // Load creator relationship
      $announcement->load(['creator' => function ($query) {
        $query->select('id', 'name', 'email', 'username');
      }]);

      $formattedAnnouncement = [
        'id' => $announcement->id,
        'title' => $announcement->title,
        'description' => $announcement->description,
        'created_by' => $announcement->creator ? $announcement->creator->name : 'Unknown',
        'created_at' => $announcement->created_at,
        'date_time' => $announcement->created_at ? $announcement->created_at->diffForHumans() : null,
      ];

      return ApiResponse::success(
        $formattedAnnouncement,
        $this->translationService->getTranslationForApiResponse('announcement_updated', 'messages') ?? 'Announcement updated successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Update Team Announcement Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'announcement_id' => $id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Delete a team announcement (soft delete)
   * Requires announcement id in URL
   */
  public function deleteTeamAnnouncement(Request $request, string $id)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }

      // Find announcement
      $announcement = TeamAnnouncement::where('id', $id)
        ->whereNull('deleted_at')
        ->first();

      if (!$announcement) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('announcement_not_found', 'messages') ?? 'Announcement not found.',
          404
        );
      }

      // Ensure requester is a manager of this team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $announcement->team_id)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Soft delete announcement
      $announcement->delete();

      return ApiResponse::success(
        null,
        $this->translationService->getTranslationForApiResponse('announcement_deleted', 'messages') ?? 'Announcement deleted successfully'
      );
    } catch (\Exception $e) {
      Log::error('Delete Team Announcement Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'announcement_id' => $id,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Register a team for a tournament
   * Requires team_id and tournament_id in request body
   * User must be a manager of the team
   */
  public function registerTeamForTournament($teamId, $tournamentId, Request $request)
  {
    try {
      $user = $request->user('sanctum');

      if (!$user) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
      }


      // Check if user is a manager of the team
      if (!$this->teamsService->isUserManagerOfTeam($user->id, $teamId)) {
        return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_team_manager', 'messages'), 403);
      }

      // Check if team exists and is active
      $team = Team::where('id', $teamId)
        ->whereNull('deleted_at')
        ->first();

      if (!$team) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found',
          404
        );
      }

      // Check if tournament exists
      $tournament = Tournament::where('id', $tournamentId)
        ->whereNull('deleted_at')
        ->first();

      if (!$tournament) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
          404
        );
      }

      // Check if registration already exists
      $existingRegistration = TeamsTournamentRegistration::where('team_id', $teamId)
        ->where('tournament_id', $tournamentId)
        ->first();

      if ($existingRegistration) {
        return ApiResponse::error(
          $this->translationService->getTranslationForApiResponse('team_already_registered', 'messages') ?? 'Team is already registered for this tournament',
          409
        );
      }

      // Validate members array if provided
      $members = $request->input('members', []);
      if (!is_array($members)) {
        return ApiResponse::error('Members must be an array', 422);
      }

      // Create registration
      $registration = TeamsTournamentRegistration::create([
        'id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'tournament_id' => $tournamentId,
      ]);

      // Store team members for tournament if provided
      if (!empty($members)) {
        foreach ($members as $memberData) {
          if (!isset($memberData['member_id']) || !isset($memberData['member_type'])) {
            continue;
          }

          // Verify member belongs to the team
          $memberId = $memberData['member_id'];
          $memberType = $memberData['member_type']; // 'manager' or 'member'

          $isValidMember = false;
          if ($memberType === 'manager') {
            $isValidMember = TeamManager::where('team_id', $teamId)
              ->where('user_id', $memberId)
              ->whereNull('deleted_at')
              ->exists();
          } elseif ($memberType === 'member') {
            $isValidMember = TeamMember::where('team_id', $teamId)
              ->where('user_id', $memberId)
              ->where(function ($query) {
                $query->where('is_admin_approved', true)
                  ->orWhere('is_manager_approved', true);
              })
              ->exists();
          }

          if ($isValidMember) {
            // Check if this member is already registered for this tournament to avoid duplicate entry
            $existingMemberForTournament = TeamMemberForTournament::where('tournament_id', $tournamentId)
              ->where('team_id', $teamId)
              ->where('member_id', $memberId)
              ->first();

            if (!$existingMemberForTournament) {
              TeamMemberForTournament::create([
                'id' => (string) Str::uuid(),
                'tournament_id' => $tournamentId,
                'team_id' => $teamId,
                'member_id' => $memberId,
                'member_type' => $memberType,
              ]);
            }
          }
        }
      }

      // Load relationships
      $registration->load(['team:id,team_name,slug,icon', 'tournament:id,name,alias']);

      // Dispatch job to send email notifications to all team members asynchronously
      SendTeamTournamentRegistrationEmails::dispatch($teamId, $tournamentId);

      $formattedRegistration = [
        'id' => $registration->id,
        'team_id' => $registration->team_id,
        'tournament_id' => $registration->tournament_id,
        'team' => [
          'id' => $registration->team->id,
          'name' => $registration->team->team_name,
          'slug' => $registration->team->slug,
          'icon' => $registration->team->icon,
        ],
        'tournament' => [
          'id' => $registration->tournament->id,
          'name' => $registration->tournament->name,
          'alias' => $registration->tournament->alias,
        ],
        'registered_at' => $registration->created_at,
        'members_count' => count($members),
      ];

      return ApiResponse::success(
        $formattedRegistration,
        $this->translationService->getTranslationForApiResponse('team_registered_successfully', 'messages') ?? 'Team registered for tournament successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Register Team for Tournament Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'user_id' => $request->user('sanctum')?->id,
        'team_id' => $request->input('team_id'),
        'tournament_id' => $request->input('tournament_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get paginated list of tournaments for team registration (public API)
   * Returns tournaments with registration count and basic info
   */
  public function getAvailableTournaments(Request $request)
  {
    try {
      // Validate pagination params
      $request->validate([
        'page' => 'sometimes|integer|min:1',
        'per_page' => 'sometimes|integer|min:1|max:100',
        'search' => 'sometimes|string|max:255',
      ]);

      $perPage = (int) $request->get('per_page', 12);
      $page = (int) $request->get('page', 1);

      // Build query for tournaments
      $query = Tournament::with([
        'game:id,title',
        'game.translations',
        'tournament_status:id,name',
        'tournament_status.translations'
      ])
        ->whereNull('deleted_at')
        ->where('is_for_teams', true);
      // Filter by status if needed - show only active/open tournaments
      // Remove the whereHas filter to show all non-deleted tournaments
      // You can add status filtering later if needed

      // Apply search filter
      if ($request->filled('search')) {
        $search = $request->get('search');
        $query->where(function ($q) use ($search) {
          $q->where('name', 'like', "%{$search}%")
            ->orWhere('alias', 'like', "%{$search}%")
            ->orWhere('tagline', 'like', "%{$search}%")
            ->orWhereHas('game', function ($gameQuery) use ($search) {
              $gameQuery->where('name', 'like', "%{$search}%");
            });
        });
      }

      // Order by created_at descending
      $query->orderByDesc('created_at');

      // Get total count before pagination
      $total = $query->count();

      // Paginate
      $tournaments = $query->skip(($page - 1) * $perPage)
        ->take($perPage)
        ->get();

      // Transform tournaments with registration counts
      $transformedTournaments = $tournaments->map(function ($tournament) {
        // Apply translations
        $tournament->applyTranslations();
        $tournament->game?->applyTranslations();
        $tournament->tournament_status?->applyTranslations();

        // Count registered teams
        $teamCount = TeamsTournamentRegistration::where('tournament_id', $tournament->id)->count();

        // Format prize pool
        $prizePool = $tournament->prize_summary ?? $tournament->prize ?? 'TBD';
        if ($tournament->currency && $tournament->prize) {
          $prizePool = $tournament->currency === 'USD' ? '$' : '';
          $prizePool .= $tournament->prize;
        }

        // Get thumbnail/icon URL (presigned if needed)
        $icon = $tournament->organizer_avatar;
        Log::debug('Tournament icon - initial value', [
          'data' => json_encode([
            'tournament_id' => $tournament->id,
            'thumbnail' => $icon,
            'thumbnail_type' => gettype($icon),
            'thumbnail_empty' => empty($icon),
            'thumbnail_length' => is_string($icon) ? strlen($icon) : 0
          ])
        ]);
        if (!empty($icon)) {
          // Check if it's already a full URL (starts with http:// or https://)
          $isFullUrl = strpos($icon, 'http://') === 0 || strpos($icon, 'https://') === 0;
          Log::debug('Tournament icon - is full URL?', [
            'data' => json_encode([
              'tournament_id' => $tournament->id,
              'icon' => $icon,
              'is_full_url' => $isFullUrl
            ])
          ]);
          if ($isFullUrl) {
            // Already a full URL - check if it's a valid S3 URL
            $isS3Url = strpos($icon, 'amazonaws.com') !== false || strpos($icon, 's3') !== false;
            Log::debug('Tournament icon - is S3 URL?', [
              'data' => json_encode([
                'tournament_id' => $tournament->id,
                'icon' => $icon,
                'is_s3_url' => $isS3Url
              ])
            ]);
            if ($isS3Url) {
              // It's already an S3 URL, use as is
              // No need to generate presigned URL
              Log::debug('Tournament icon - using S3 url as is', [
                'data' => json_encode([
                  'tournament_id' => $tournament->id,
                  'icon' => $icon
                ])
              ]);
            } else {
              // It's a full URL but not S3 (like https://example.com/thumb4.jpg)
              // This is invalid, use default image
              Log::warning('Tournament icon - full URL but not S3, using default image', [
                'data' => json_encode([
                  'tournament_id' => $tournament->id,
                  'icon' => $icon
                ])
              ]);
              $icon = '/images/defaultUserAvatar.png';
            }
          } else {
            // It's a relative path (like tournaments/thumbnails/thumb4.jpg)
            // Generate presigned S3 URL
            Log::debug('Tournament icon - relative path, trying presigned S3 URL', [
              'data' => json_encode([
                'tournament_id' => $tournament->id,
                'icon' => $icon
              ])
            ]);
            try {
              $presignedUrl = $this->storage->presignedDownloadUrl(
                $icon,
                config('app.aws_temp_url_expires')
              );
              if ($presignedUrl) {
                $icon = $presignedUrl;
                Log::debug('Tournament icon - got presignedUrl', [
                  'data' => json_encode([
                    'tournament_id' => $tournament->id,
                    'presigned_url' => $icon
                  ])
                ]);
              } else {
                Log::warning('Tournament icon - failed to get presignedUrl, using default', [
                  'data' => json_encode([
                    'tournament_id' => $tournament->id,
                    'icon' => $icon
                  ])
                ]);
                $icon = '/images/defaultUserAvatar.png';
              }
            } catch (\Throwable $e) {
              Log::warning('Failed to generate presigned URL for tournament thumbnail', [
                'error' => $e->getMessage(),
                'data' => json_encode([
                  'tournament_id' => $tournament->id,
                  'thumbnail' => $icon
                ])
              ]);
              $icon = '/images/defaultUserAvatar.png';
            }
          }
        } else {
          Log::warning('Tournament icon - thumbnail is empty, using default', [
            'data' => json_encode([
              'tournament_id' => $tournament->id
            ])
          ]);
          $icon = '/images/defaultUserAvatar.png';
        }

        return [
          'id' => $tournament->id,
          'tournament_name' => $tournament->name,
          'game_name' => $tournament->game?->name ?? 'Unknown Game',
          'prize_pool' => $prizePool,
          'start_date' => $tournament->start_date?->format('Y-m-d'),
          'end_date' => $tournament->end_date?->format('Y-m-d'),
          'registration_end_date' => $tournament->registration_end_date?->format('Y-m-d'),
          'calculated_status' => $tournament->getCalculatedStatus(),
          'team_count' => $teamCount,
          'max_teams' => $tournament->max_teams ?? 0,
          'status' => strtolower($tournament->tournament_status?->name ?? 'unknown'),
          'icon' => $icon,
          'alias' => $tournament->alias,
          'description' => $tournament->description,
          'tagline' => $tournament->tagline,
        ];
      });

      // Create paginated response
      $paginatedData = new \Illuminate\Pagination\LengthAwarePaginator(
        $transformedTournaments,
        $total,
        $perPage,
        $page,
        [
          'path' => $request->url(),
          'query' => $request->query()
        ]
      );

      return ApiResponse::success(
        $paginatedData,
        $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages') ?? 'Tournaments fetched successfully'
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Team Tournaments Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'request' => $request->all(),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get upcoming tournaments for a team (from TeamsTournamentRegistration)
   * Returns tournaments where team is registered and deadline is in the future
   */
  public function getTeamUpcomingTournaments(Request $request, string $identifier)
  {
    try {
      // Find team by ID or slug
      $team = Str::isUuid($identifier)
        ? Team::where('id', $identifier)->firstOrFail()
        : Team::where('slug', $identifier)->firstOrFail();

      // Get tournament registrations for this team
      $registrations = TeamsTournamentRegistration::where('team_id', $team->id)
        ->with([
          'tournament' => function ($query) {
            $query->with([
              'game:id,title',
              'game.translations',
              'tournament_status:id,name',
              'tournament_status.translations',
              'images:id,tournament_id,image_path,is_primary',
              'images.translations',
              'categories:id,name',
              'categories.translations',
              'translations'
            ])
              ->where('deadline', '>=', now()); // Only upcoming tournaments
          }
        ])
        ->orderBy('created_at', 'desc')
        ->get();

      // Filter out registrations with null tournaments
      $validRegistrations = $registrations->filter(function ($registration) {
        return $registration->tournament !== null;
      });

      // Get all unique tournament IDs
      $tournamentIds = $validRegistrations->pluck('tournament.id')->unique()->toArray();

      // Get teams participated counts for all tournaments in one query
      $teamsCounts = [];
      if (!empty($tournamentIds)) {
        $teamsCounts = TeamsTournamentRegistration::whereIn('tournament_id', $tournamentIds)
          ->selectRaw('tournament_id, COUNT(*) as count')
          ->groupBy('tournament_id')
          ->pluck('count', 'tournament_id')
          ->toArray();
      }

      // Format the response
      $upcomingTournaments = $validRegistrations
        ->map(function ($registration) use ($teamsCounts) {
          $tournament = $registration->tournament;

          // Apply translations
          $tournament = TranslationHelper::applyToModels($tournament);
          if ($tournament->game) {
            $tournament->game = TranslationHelper::applyToModels($tournament->game);
          }
          if ($tournament->tournament_status) {
            $tournament->tournament_status = TranslationHelper::applyToModels($tournament->tournament_status);
          }
          if ($tournament->categories) {
            $tournament->categories = $tournament->categories->map(function ($category) {
              return TranslationHelper::applyToModels($category);
            });
          }

          // Generate presigned URLs for tournament images
          $images = [];
          if ($tournament->images && $tournament->images->isNotEmpty()) {
            foreach ($tournament->images as $image) {
              try {
                $images[] = [
                  'id' => $image->id,
                  'image_path' => $image->image_path,
                  'image_url' => $this->storage->presignedDownloadUrl(
                    $image->image_path,
                    config('app.aws_temp_url_expires')
                  ),
                  'is_primary' => $image->is_primary ?? false,
                ];
              } catch (\Throwable $e) {
                // Skip images that fail to generate presigned URL
              }
            }
          }

          // Format categories
          $categories = [];
          if ($tournament->categories && $tournament->categories->isNotEmpty()) {
            foreach ($tournament->categories as $category) {
              $categories[] = [
                'id' => $category->id,
                'name' => $category->name ?? null,
              ];
            }
          }

          // Get teams participated count for this tournament from pre-loaded counts
          $teamsParticipatedCount = $teamsCounts[$tournament->id] ?? 0;

          return [
            'id' => $tournament->id,
            'name' => $tournament->name ?? null,
            'tagline' => $tournament->tagline ?? null,
            'images' => $images,
            'categories' => $categories,
            'tournament_status' => $tournament->tournament_status ? [
              'id' => $tournament->tournament_status->id,
              'name' => $tournament->tournament_status->name ?? null,
            ] : null,
            'prize' => $tournament->prize ?? null,
            'team_size' => $tournament->team_size ?? null,
            'max_teams' => $tournament->max_teams ?? null,
            'tournament_link' => $tournament->tournament_link ?? null,
            'teams_participated_count' => $teamsParticipatedCount,
            'deadline' => $tournament->deadline ?? null,
            'start_date' => $tournament->start_date?->format('Y-m-d'),
            'end_date' => $tournament->end_date?->format('Y-m-d'),
            'registration_end_date' => $tournament->registration_end_date?->format('Y-m-d'),
            'calculated_status' => $tournament->getCalculatedStatus(),
            'currency' => $tournament->currency ?? null,
            'game' => $tournament->game ? [
              'id' => $tournament->game->id,
              'name' => $tournament->game->title ?? $tournament->game->name ?? null,
            ] : null,
            'registered_at' => $registration->created_at ?? null,
          ];
        })
        ->values()
        ->toArray();

      return ApiResponse::success(
        $upcomingTournaments,
        $this->translationService->getTranslationForApiResponse('tournaments_retrieved', 'messages') ?? 'Upcoming tournaments retrieved successfully'
      );
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error(
        $this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found',
        404
      );
    } catch (\Exception $e) {
      Log::error('Get Team Upcoming Tournaments Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'team_identifier' => $identifier,
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }

  /**
   * Get combined list of managers and members for a team in a tournament
   * Returns array of players (managers + members) with id, name, image
   * 
   * @param string $identifier Tournament ID or slug/alias
   * @param Request $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function getTeamMembersForTournament($identifier, Request $request)
  {
    try {
      $request->validate([
        'team_id' => 'required|uuid|exists:teams,id',
      ]);

      $teamId = $request->get('team_id');

      // Find tournament by ID or alias/slug
      $tournamentQuery = Tournament::query()->where('is_for_teams', true);

      // Check if identifier is UUID
      if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $identifier)) {
        $tournamentQuery->where('id', $identifier);
      } else {
        $tournamentQuery->where('alias', $identifier);
      }

      $tournament = $tournamentQuery->firstOrFail();

      // Get team
      $team = Team::where('id', $teamId)->whereNull('deleted_at')->firstOrFail();

      // Get managers
      $managers = TeamManager::where('team_id', $teamId)
        ->whereNull('deleted_at')
        ->with('user:id,name,username,avatar')
        ->get();

      // Get approved members
      $members = TeamMember::where('team_id', $teamId)
        ->where(function ($query) {
          $query->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->with('user:id,name,username,avatar')
        ->get();

      // Combine managers and members into a single array
      $players = collect();

      // Add managers
      foreach ($managers as $manager) {
        if ($manager->user) {
          $avatarUrl = null;
          if ($manager->user->avatar) {
            try {
              $avatarUrl = $this->storage->presignedDownloadUrl($manager->user->avatar, config('app.aws_temp_url_expires'));
            } catch (\Throwable $e) {
              Log::warning("Failed to generate presigned URL for manager avatar: " . $e->getMessage());
            }
          }

          $players->push([
            'id' => $manager->user->id,
            'name' => $manager->user->name,
            'username' => $manager->user->username,
            'avatar' => $manager->user->avatar,
            'avatar_url' => $avatarUrl,
            'type' => 'manager',
          ]);
        }
      }

      // Add members
      foreach ($members as $member) {
        if ($member->user) {
          $avatarUrl = null;
          if ($member->user->avatar) {
            try {
              $avatarUrl = $this->storage->presignedDownloadUrl($member->user->avatar, config('app.aws_temp_url_expires'));
            } catch (\Throwable $e) {
              Log::warning("Failed to generate presigned URL for member avatar: " . $e->getMessage());
            }
          }

          $players->push([
            'id' => $member->user->id,
            'name' => $member->user->name,
            'username' => $member->user->username,
            'avatar' => $member->user->avatar,
            'avatar_url' => $avatarUrl,
            'type' => 'member',
          ]);
        }
      }

      return ApiResponse::success(
        [
          'tournament_id' => $tournament->id,
          'tournament_name' => $tournament->name,
          'team_id' => $team->id,
          'team_name' => $team->team_name,
          'players' => $players->values()->toArray(),
          'total_players' => $players->count(),
        ],
        $this->translationService->getTranslationForApiResponse('team_members_retrieved', 'messages') ?? 'Team members retrieved successfully'
      );
    } catch (ModelNotFoundException $e) {
      return ApiResponse::error(
        $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament or team not found',
        404
      );
    } catch (ValidationException $e) {
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
    } catch (\Exception $e) {
      Log::error('Get Team Members For Tournament Error: ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString(),
        'tournament_identifier' => $identifier,
        'team_id' => $request->get('team_id'),
      ]);
      return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
    }
  }
}
