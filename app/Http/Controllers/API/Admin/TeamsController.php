<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Team;
use App\Models\SkillLevel;
use App\Models\PlayStyle;
use App\Models\TeamManager;
use App\Models\TeamMember;
use App\Models\TeamBlockList;
use App\Models\User;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use App\Services\{TeamsService, TranslationService};
use App\Services\Mail\MailerContract;
use App\Constants\EmailTemplate as EmailTemplateConst;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TeamsController extends Controller
{
    protected TeamsService $teamsService;
    protected TranslationService $translationService;
    protected MailerContract $mailer;

    public function __construct(TeamsService $teamsService, TranslationService $translationService, MailerContract $mailer)
    {
        $this->teamsService = $teamsService;
        $this->translationService = $translationService;
        $this->mailer = $mailer;
    }

    /**
     * Get all teams with pagination and filtering (Admin view - all teams)
     */
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch teams process started...");
        try {
            // Validate query params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'region' => 'sometimes|string|max:255',
                'primary_game_id' => 'sometimes|uuid|exists:games,id',
                'team_is_private' => 'sometimes|boolean',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful for teams list request.");

            // Prepare filters for service
            $filters = [
                'per_page' => $request->get('per_page', 10),
                'page' => $request->get('page', 1),
                'search' => $request->get('search'),
                'region' => $request->get('region'),
                'primary_game_id' => $request->get('primary_game_id'),
                'team_is_private' => $request->get('team_is_private'),
            ];

            // Remove null/empty values
            $filters = array_filter($filters, function ($value) {
                return $value !== null && $value !== '';
            });

            // Use TeamsService to get all teams
            $teams = $this->teamsService->getAllTeams($filters);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Teams list fetched successfully.", [
                'count' => $teams->total()
            ]);

            return ApiResponse::success($teams, $this->translationService->getTranslationForApiResponse('teams_retrieved', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for teams list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch teams failed with exception.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get full details for a team by ID (managers, members, counts, relations)
     */
    public function show($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching team details...", ['id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team detail.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            // Fetch team completely fresh from database - bypass all caching
            // Use a new query instance to avoid any model caching
            $team = (new Team())->newQuery()
                ->with([
                    'primaryGame:id,title',
                    'skillLevels:id,name',
                    'playStyles:id,name',
                    'managers' => function ($q) {
                        $q->select('users.id', 'name', 'email', 'username', 'avatar', 'is_verified')
                            ->withPivot('id', 'is_admin_approved', 'is_active', 'created_at');
                    },
                    'members.user:id,name,email,username,avatar,is_verified',
                ])
                ->withCount([
                    'members as total_members',
                    'managers as total_managers',
                    'followers as total_followers',
                ])
                ->where('id', $id)
                ->firstOrFail();

            // Force reload relationships to ensure fresh data from pivot tables
            $team->load([
                'primaryGame:id,title',
                'skillLevels:id,name',
                'playStyles:id,name',
            ]);

            // Append presigned icon URL
            $team = $this->teamsService->appendIconUrl($team);

            // Make sure booleans are visible
            $team->makeVisible(['is_team_verified_by_admin', 'is_active', 'team_is_private']);

            $managers = $team->managers->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'username' => $user->username,
                    'avatar' => $user->avatar,
                    'is_verified' => $user->is_verified,
                    'pivot_id' => $user->pivot?->id,
                    'is_admin_approved' => $user->pivot?->is_admin_approved,
                    'is_active' => $user->pivot?->is_active,
                    'assigned_at' => $user->pivot?->created_at,
                ];
            });

            // Approved members: either admin or manager approved
            $approvedMembers = $team->members->filter(function ($member) {
                return method_exists($member, 'isApproved')
                    ? $member->isApproved()
                    : ($member->is_admin_approved || $member->is_manager_approved);
            });

            $members = $approvedMembers->map(function ($member) {
                return [
                    'id' => $member->id,
                    'user_id' => $member->user_id,
                    'name' => $member->user->name ?? null,
                    'email' => $member->user->email ?? null,
                    'username' => $member->user->username ?? null,
                    'avatar' => $member->user->avatar ?? null,
                    'is_verified' => $member->user->is_verified ?? null,
                    'is_admin_approved' => $member->is_admin_approved,
                    'is_manager_approved' => $member->is_manager_approved,
                    'joined_at' => $member->created_at,
                ];
            });

            // Use getRawOriginal() to get actual database values, not translated values
            $response = [
                'id' => $team->id,
                'team_name' => $team->getRawOriginal('team_name') ?? $team->team_name,
                'team_description' => $team->getRawOriginal('team_description') ?? $team->team_description,
                'primary_game' => $team->primaryGame,
                'region' => $team->region,
                'team_size' => $team->team_size,
                'team_is_private' => $team->team_is_private,
                'is_team_verified_by_admin' => $team->is_team_verified_by_admin,
                'is_active' => $team->is_active,
                'skill_levels' => $team->skillLevels,
                'play_styles' => $team->playStyles,
                'icon' => $team->icon,
                'total_members' => $team->total_members,
                'total_managers' => $team->total_managers,
                'total_followers' => $team->total_followers,
                'managers' => $managers,
                'members' => $members,
                'created_at' => $team->created_at,
                'updated_at' => $team->updated_at,
                'additional_requirements' => $team->getRawOriginal('additional_requirements') ?? $team->additional_requirements,
            ];

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team details fetched successfully.", ['id' => $id]);

            return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('team_retrieved', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team detail.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch team detail failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List all join requests for a given team
     */
    public function teamJoinRequests($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching team join requests...", ['id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team join requests.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            // Ensure team exists
            $team = Team::findOrFail($id);

            // Only pending requests: neither admin nor manager approved
            $requests = TeamMember::with([
                'user:id,name,email,username,avatar,is_verified',
            ])
                ->where('team_id', $team->id)
                ->where(function ($q) {
                    $q->where('is_admin_approved', false)->orWhereNull('is_admin_approved');
                })
                ->where(function ($q) {
                    $q->where('is_manager_approved', false)->orWhereNull('is_manager_approved');
                })
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($member) {
                    return [
                        'id' => $member->id,
                        'user_id' => $member->user_id,
                        'user' => $member->user,
                        'is_admin_approved' => $member->is_admin_approved,
                        'is_manager_approved' => $member->is_manager_approved,
                        'requested_at' => $member->created_at,
                    ];
                });

            if ($requests->isEmpty()) {
                return ApiResponse::success(
                    [],
                    $this->translationService->getTranslationForApiResponse('no_requests_found', 'messages') ?? 'No requests found'
                );
            }

            return ApiResponse::success($requests, $this->translationService->getTranslationForApiResponse('team_requests_retrieved', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for join requests.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch join requests failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Admin approve one or many join requests (marks is_admin_approved = true)
     */
    public function adminApproveJoinRequests(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Approving join requests as admin...");
        try {
            $data = $request->validate([
                'member_ids' => 'required|array|min:1',
                'member_ids.*' => 'uuid|exists:team_members,id',
            ]);

            $memberIds = $data['member_ids'];

            $members = TeamMember::with(['user:id,name,email,username,avatar,is_verified', 'team:id,team_name,is_team_verified_by_admin'])
                ->whereIn('id', $memberIds)
                ->get();

            if ($members->isEmpty()) {
                return ApiResponse::success(
                    [],
                    $this->translationService->getTranslationForApiResponse('no_requests_found', 'messages') ?? 'No requests found'
                );
            }

            DB::beginTransaction();
            TeamMember::whereIn('id', $memberIds)->update(['is_admin_approved' => true]);
            DB::commit();

            $updated = $members->map(function ($member) {
                $member->is_admin_approved = true;
                return [
                    'id' => $member->id,
                    'team_id' => $member->team_id,
                    'user_id' => $member->user_id,
                    'user' => $member->user,
                    'is_admin_approved' => $member->is_admin_approved,
                    'is_manager_approved' => $member->is_manager_approved,
                    'requested_at' => $member->created_at,
                ];
            })->values();

            // Send email notifications for approved join requests (only for verified teams)
            foreach ($members as $member) {
                if ($member->team && $member->team->is_team_verified_by_admin && $member->user && $member->user->email) {
                    try {
                        $this->mailer->send($member->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                            'user_name' => $member->user->name ?? 'User',
                            'team_name' => $member->team->team_name ?? 'Team',
                            'action' => 'join request approved',
                            'message' => '<p>Your join request has been approved for the team <strong>' . ($member->team->team_name ?? 'Team') . '</strong>. Welcome to the team!</p>',
                        ]);
                        Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for adminApproveJoinRequests.", [
                            'team_id' => $member->team_id,
                            'user_id' => $member->user_id,
                            'email' => $member->user->email
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for adminApproveJoinRequests.", [
                            'error' => $e->getMessage(),
                            'team_id' => $member->team_id,
                            'user_id' => $member->user_id
                        ]);
                    }
                }
            }

            return ApiResponse::success(
                $updated,
                $this->translationService->getTranslationForApiResponse('team_requests_retrieved', 'messages')
            );
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for adminApproveJoinRequests.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Admin approve join requests failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get approved (admin or manager) users of a team for manager assignment
     */
    public function getApprovedMembersForManager($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching approved members for manager assignment...", ['id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for getApprovedMembersForManager.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            $approvedMembers = TeamMember::with(['user:id,name,email,username,avatar,is_verified'])
                ->where('team_id', $id)
                ->where(function ($q) {
                    $q->where('is_admin_approved', true)->orWhere('is_manager_approved', true);
                })
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($member) {
                    return [
                        'member_id' => $member->id,
                        'user_id' => $member->user_id,
                        'user' => $member->user,
                        'is_admin_approved' => $member->is_admin_approved,
                        'is_manager_approved' => $member->is_manager_approved,
                        'approved_at' => $member->updated_at ?? $member->created_at,
                    ];
                });

            return ApiResponse::success(
                $approvedMembers,
                $this->translationService->getTranslationForApiResponse('team_requests_retrieved', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch approved members for manager assignment failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Assign a user as manager for a team (admin action)
     */
    public function makeManager(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Assigning manager for team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            $team = Team::findOrFail($id);

            // Ensure the user is an approved member
            $isApprovedMember = TeamMember::where('team_id', $team->id)
                ->where('user_id', $data['user_id'])
                ->where(function ($q) {
                    $q->where('is_admin_approved', true)->orWhere('is_manager_approved', true);
                })
                ->exists();

            if (!$isApprovedMember) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('join_request_not_found', 'messages'),
                    422
                );
            }

            // Check if already a manager (including soft deleted)
            $existing = TeamManager::withTrashed()
                ->where('team_id', $team->id)
                ->where('user_id', $data['user_id'])
                ->first();

            if ($existing) {
                // Restore and activate if was deleted/inactive
                $existing->restore();
                $existing->is_active = true;
                $existing->is_admin_approved = true;
                $existing->save();

                // Remove from team members list after promotion
                TeamMember::where('team_id', $team->id)
                    ->where('user_id', $data['user_id'])
                    ->delete();

                $existing->load(['user:id,name,email,username,avatar,is_verified', 'team:id,team_name']);

                // Send email notification if team is verified
                if ($team->is_team_verified_by_admin && $existing->user && $existing->user->email) {
                    try {
                        $this->mailer->send($existing->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                            'user_name' => $existing->user->name ?? 'User',
                            'team_name' => $team->team_name ?? 'Team',
                            'action' => 'made manager',
                            'message' => '<p>You have been promoted to manager of the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                        ]);
                        Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for makeManager (existing).", [
                            'team_id' => $id,
                            'user_id' => $data['user_id'],
                            'email' => $existing->user->email
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for makeManager (existing).", [
                            'error' => $e->getMessage(),
                            'team_id' => $id,
                            'user_id' => $data['user_id']
                        ]);
                    }
                }

                return ApiResponse::success(
                    [
                        'id' => $existing->id,
                        'team' => $existing->team,
                        'user' => $existing->user,
                        'is_active' => $existing->is_active,
                        'is_admin_approved' => $existing->is_admin_approved,
                    ],
                    $this->translationService->getTranslationForApiResponse('team_manager_active_status_updated', 'messages')
                );
            }

            // Create new manager record
            $manager = TeamManager::create([
                'id' => (string) Str::uuid(),
                'team_id' => $team->id,
                'user_id' => $data['user_id'],
                'is_admin_approved' => true,
                'is_active' => true,
            ]);

            // Remove from team members list after promotion
            TeamMember::where('team_id', $team->id)
                ->where('user_id', $data['user_id'])
                ->delete();

            $manager->load(['user:id,name,email,username,avatar,is_verified', 'team:id,team_name']);

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $manager->user && $manager->user->email) {
                try {
                    $this->mailer->send($manager->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $manager->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'made manager',
                        'message' => '<p>You have been promoted to manager of the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for makeManager.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $manager->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for makeManager.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            return ApiResponse::success(
                $manager,
                $this->translationService->getTranslationForApiResponse('team_manager_changed', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for makeManager.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for makeManager.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): makeManager failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Remove a manager from a team (admin action)
     * Uses both team_id and user_id to search and remove manager
     * Re-adds the removed manager as a normal approved team member
     */
    public function removeManager(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Removing manager for team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            // Verify team exists
            $team = Team::findOrFail($id);

            // Search for manager using both team_id and user_id
            $manager = TeamManager::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->whereNull('deleted_at')
                ->with(['user:id,name,email,username,avatar,is_verified'])
                ->first();

            if (!$manager) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('team_manager_not_found', 'messages'),
                    404
                );
            }

            DB::beginTransaction();

            // Remove manager
            $manager->delete();

            // Re-add as normal approved team member
            $existingMember = TeamMember::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->first();

            if ($existingMember) {
                // Update existing member to be fully approved
                $existingMember->is_admin_approved = true;
                $existingMember->is_manager_approved = true;
                $existingMember->save();
            } else {
                // Create new team member entry
                TeamMember::create([
                    'id' => (string) Str::uuid(),
                    'team_id' => $id,
                    'user_id' => $data['user_id'],
                    'is_admin_approved' => true,
                    'is_manager_approved' => true,
                ]);
            }

            DB::commit();

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $manager->user && $manager->user->email) {
                try {
                    $this->mailer->send($manager->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $manager->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'removed as manager',
                        'message' => '<p>You have been removed as manager from the team <strong>' . ($team->team_name ?? 'Team') . '</strong> and re-added as a regular team member.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for removeManager.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $manager->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for removeManager.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Manager removed and re-added as team member.", [
                'team_id' => $id,
                'user_id' => $data['user_id']
            ]);

            return ApiResponse::success(
                ['id' => $manager->id, 'team_id' => $id, 'user_id' => $data['user_id']],
                $this->translationService->getTranslationForApiResponse('team_manager_deleted', 'messages') ?? 'Manager removed and added as team member'
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for removeManager.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): removeManager failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get all users for adding as team member (with search)
     * Excludes users who are already members of the team
     */
    public function getUsersForAddMember(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching users for add member...", ['team_id' => $id]);
        try {
            // Validate team exists
            $team = Team::findOrFail($id);

            $request->validate([
                'search' => 'sometimes|string|max:255',
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
            ]);

            // Get user IDs who are already members of this team
            $existingMemberIds = TeamMember::where('team_id', $id)
                ->pluck('user_id')
                ->toArray();

            // Get user IDs who are managers of this team
            $managerIds = TeamManager::where('team_id', $id)
                ->whereNull('deleted_at')
                ->pluck('user_id')
                ->toArray();

            // Combine both lists to exclude
            $excludeUserIds = array_unique(array_merge($existingMemberIds, $managerIds));

            $query = User::query()
                ->select('id', 'name', 'email', 'username', 'avatar', 'is_verified')
                ->where('is_guest', false)
                ->whereNotIn('id', $excludeUserIds);

            // Search by name or email
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%")
                        ->orWhere('username', 'LIKE', "%{$search}%");
                });
            }

            $perPage = $request->get('per_page', 20);
            $users = $query->orderBy('name', 'asc')->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Users fetched successfully.", [
                'count' => $users->total(),
                'team_id' => $id
            ]);

            return ApiResponse::success($users, $this->translationService->getTranslationForApiResponse('users_retrieved', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for getUsersForAddMember.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): getUsersForAddMember failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Add a user as team member
     */
    public function addMember(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Adding member to team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            // Verify team exists
            $team = Team::findOrFail($id);

            // Check if user is already a manager
            $isManager = TeamManager::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->whereNull('deleted_at')
                ->exists();

            if ($isManager) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('user_is_manager', 'messages') ?? 'User is already a manager. Remove from managers first.',
                    422
                );
            }

            // Check if member already exists
            $existingMember = TeamMember::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->first();

            if ($existingMember) {
                // Update to approved if exists but not approved
                $existingMember->is_admin_approved = true;
                $existingMember->save();

                $existingMember->load(['user:id,name,email,username,avatar,is_verified']);

                // Send email notification if team is verified
                if ($team->is_team_verified_by_admin && $existingMember->user && $existingMember->user->email) {
                    try {
                        $this->mailer->send($existingMember->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                            'user_name' => $existingMember->user->name ?? 'User',
                            'team_name' => $team->team_name ?? 'Team',
                            'action' => 'added to team',
                            'message' => '<p>You have been successfully added as a member of the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                        ]);
                        Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for addMember (existing).", [
                            'team_id' => $id,
                            'user_id' => $data['user_id'],
                            'email' => $existingMember->user->email
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for addMember (existing).", [
                            'error' => $e->getMessage(),
                            'team_id' => $id,
                            'user_id' => $data['user_id']
                        ]);
                    }
                }

                Log::info(__METHOD__ . "(" . __LINE__ . "): Member already exists, updated approval.", [
                    'team_id' => $id,
                    'user_id' => $data['user_id']
                ]);

                return ApiResponse::success(
                    $existingMember,
                    $this->translationService->getTranslationForApiResponse('member_updated', 'messages') ?? 'Member updated successfully'
                );
            }

            DB::beginTransaction();

            // Create new team member
            $member = TeamMember::create([
                'id' => (string) Str::uuid(),
                'team_id' => $id,
                'user_id' => $data['user_id'],
                'is_admin_approved' => true,
                'is_manager_approved' => false,
            ]);

            $member->load(['user:id,name,email,username,avatar,is_verified']);

            DB::commit();

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $member->user && $member->user->email) {
                try {
                    $this->mailer->send($member->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $member->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'added to team',
                        'message' => '<p>You have been successfully added as a member of the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for addMember.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $member->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for addMember.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Member added successfully.", [
                'team_id' => $id,
                'user_id' => $data['user_id']
            ]);

            return ApiResponse::success(
                $member,
                $this->translationService->getTranslationForApiResponse('member_added', 'messages') ?? 'Member added successfully',
                201
            );
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for addMember.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for addMember.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): addMember failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Remove a member from a team
     */
    public function removeMember(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Removing member from team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            // Verify team exists
            $team = Team::findOrFail($id);

            // Find and remove the team member
            $member = TeamMember::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->with(['user:id,name,email,username,avatar,is_verified'])
                ->first();

            if (!$member) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('member_not_found', 'messages') ?? 'Member not found',
                    404
                );
            }

            $member->delete();

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $member->user && $member->user->email) {
                try {
                    $this->mailer->send($member->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $member->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'removed from team',
                        'message' => '<p>You have been removed from the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for removeMember.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $member->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for removeMember.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Member removed successfully.", [
                'team_id' => $id,
                'user_id' => $data['user_id']
            ]);

            return ApiResponse::success(
                ['id' => $member->id, 'team_id' => $id, 'user_id' => $data['user_id']],
                $this->translationService->getTranslationForApiResponse('member_removed', 'messages') ?? 'Member removed successfully'
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for removeMember.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for removeMember.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): removeMember failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Block a user from a team
     */
    public function blockUser(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Blocking user from team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            // Verify team exists
            $team = Team::findOrFail($id);

            // Check if user is already blocked
            $existingBlock = TeamBlockList::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->first();

            if ($existingBlock) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('user_already_blocked', 'messages') ?? 'User is already blocked',
                    422
                );
            }

            DB::beginTransaction();

            // Remove user from TeamMember if they exist as a member
            $existingMember = TeamMember::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->first();

            if ($existingMember) {
                $existingMember->delete();
                Log::info(__METHOD__ . "(" . __LINE__ . "): Removed user from team members before blocking.", [
                    'team_id' => $id,
                    'user_id' => $data['user_id']
                ]);
            }

            // Create block entry
            $blockEntry = TeamBlockList::create([
                'id' => (string) Str::uuid(),
                'team_id' => $id,
                'user_id' => $data['user_id'],
            ]);

            $blockEntry->load(['user:id,name,email,username,avatar,is_verified']);

            DB::commit();

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $blockEntry->user && $blockEntry->user->email) {
                try {
                    $this->mailer->send($blockEntry->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $blockEntry->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'blocked',
                        'message' => '<p>You have been blocked from the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for blockUser.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $blockEntry->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for blockUser.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): User blocked successfully.", [
                'team_id' => $id,
                'user_id' => $data['user_id']
            ]);

            return ApiResponse::success(
                $blockEntry,
                $this->translationService->getTranslationForApiResponse('user_blocked', 'messages') ?? 'User blocked successfully',
            );
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for blockUser.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for blockUser.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): blockUser failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Unblock a user from a team
     */
    public function unblockUser(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Unblocking user from team...", ['team_id' => $id]);
        try {
            $data = $request->validate([
                'user_id' => 'required|uuid|exists:users,id',
            ]);

            // Verify team exists
            $team = Team::findOrFail($id);

            // Find the block entry
            $blockEntry = TeamBlockList::where('team_id', $id)
                ->where('user_id', $data['user_id'])
                ->with(['user:id,name,email,username,avatar,is_verified'])
                ->first();

            if (!$blockEntry) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('user_not_blocked', 'messages') ?? 'User is not blocked',
                    404
                );
            }

            DB::beginTransaction();

            // Delete the block entry
            $blockEntry->delete();

            DB::commit();

            // Send email notification if team is verified
            if ($team->is_team_verified_by_admin && $blockEntry->user && $blockEntry->user->email) {
                try {
                    $this->mailer->send($blockEntry->user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $blockEntry->user->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'unblocked',
                        'message' => '<p>You have been unblocked from the team <strong>' . ($team->team_name ?? 'Team') . '</strong>.</p>',
                    ]);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Team notification email sent for unblockUser.", [
                        'team_id' => $id,
                        'user_id' => $data['user_id'],
                        'email' => $blockEntry->user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send team notification email for unblockUser.", [
                        'error' => $e->getMessage(),
                        'team_id' => $id,
                        'user_id' => $data['user_id']
                    ]);
                }
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): User unblocked successfully.", [
                'team_id' => $id,
                'user_id' => $data['user_id']
            ]);

            return ApiResponse::success(
                ['id' => $blockEntry->id, 'team_id' => $id, 'user_id' => $data['user_id']],
                $this->translationService->getTranslationForApiResponse('user_unblocked', 'messages') ?? 'User unblocked successfully'
            );
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for unblockUser.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for unblockUser.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): unblockUser failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * View blocked users for a team
     */
    public function viewBlockedUsers($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching blocked users...", ['team_id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for viewBlockedUsers.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            $blockedUsers = TeamBlockList::with(['user:id,name,email,username,avatar,is_verified'])
                ->where('team_id', $id)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($block) {
                    return [
                        'id' => $block->id,
                        'user_id' => $block->user_id,
                        'user' => $block->user,
                        'blocked_at' => $block->created_at,
                    ];
                });

            Log::info(__METHOD__ . "(" . __LINE__ . "): Blocked users fetched successfully.", [
                'team_id' => $id,
                'count' => $blockedUsers->count()
            ]);

            return ApiResponse::success(
                $blockedUsers,
                $this->translationService->getTranslationForApiResponse('blocked_users_retrieved', 'messages') ?? 'Blocked users retrieved successfully'
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch blocked users failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * SkillLevel CRUD Methods
     */

    /**
     * Get all skill levels
     */
    public function skillLevelsIndex(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch skill levels process started...");
        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
            ]);

            $query = SkillLevel::query();

            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where('name', 'LIKE', "%{$search}%");
            }

            $perPage = $request->get('per_page', 10);
            $skillLevels = $query->orderBy('name')->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Skill levels list fetched successfully.", [
                'count' => $skillLevels->total()
            ]);

            return ApiResponse::success($skillLevels, $this->translationService->getTranslationForApiResponse('skill_levels_retrieved', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for skill levels list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch skill levels failed with exception.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get a single skill level
     */
    public function skillLevelsShow($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching skill level...", ['id' => $id]);
        try {
            $skillLevel = SkillLevel::findOrFail($id);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Skill level fetched successfully.", ['id' => $id]);
            return ApiResponse::success($skillLevel, $this->translationService->getTranslationForApiResponse('skill_level_retrieved', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Skill level not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('skill_level_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch skill level failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Create a new skill level
     */
    public function skillLevelsStore(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Creating skill level...");
        try {
            DB::beginTransaction();

            $validated = $request->validate([
                'name' => 'required|string|max:255|unique:skill_levels,name',
            ]);

            $skillLevel = SkillLevel::create($validated);

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Skill level created successfully.", ['id' => $skillLevel->id]);

            return ApiResponse::success($skillLevel, $this->translationService->getTranslationForApiResponse('skill_level_created', 'messages'), 201);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for skill level creation.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Skill level creation failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Update a skill level
     */
    public function skillLevelsUpdate(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Updating skill level...", ['id' => $id]);
        try {
            DB::beginTransaction();

            $skillLevel = SkillLevel::findOrFail($id);

            $validated = $request->validate([
                'name' => 'sometimes|string|max:255|unique:skill_levels,name,' . $skillLevel->id,
            ]);

            $skillLevel->update($validated);

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Skill level updated successfully.", ['id' => $id]);

            return ApiResponse::success($skillLevel, $this->translationService->getTranslationForApiResponse('skill_level_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Skill level not found for update.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('skill_level_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for skill level update.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Skill level update failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Delete a skill level
     */
    public function skillLevelsDestroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting skill level...", ['id' => $id]);
        try {
            DB::beginTransaction();

            $skillLevel = SkillLevel::findOrFail($id);
            $skillLevel->delete();

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Skill level deleted successfully.", ['id' => $id]);

            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('skill_level_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Skill level not found for deletion.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('skill_level_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Skill level deletion failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * PlayStyle CRUD Methods
     */

    /**
     * Get all play styles
     */
    public function playStylesIndex(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch play styles process started...");
        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
            ]);

            $query = PlayStyle::query();

            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where('name', 'LIKE', "%{$search}%");
            }

            $perPage = $request->get('per_page', 10);
            $playStyles = $query->orderBy('name')->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Play styles list fetched successfully.", [
                'count' => $playStyles->total()
            ]);

            return ApiResponse::success($playStyles, $this->translationService->getTranslationForApiResponse('play_styles_retrieved', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for play styles list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch play styles failed with exception.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get a single play style
     */
    public function playStylesShow($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching play style...", ['id' => $id]);
        try {
            $playStyle = PlayStyle::findOrFail($id);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Play style fetched successfully.", ['id' => $id]);
            return ApiResponse::success($playStyle, $this->translationService->getTranslationForApiResponse('play_style_retrieved', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Play style not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('play_style_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch play style failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Create a new play style
     */
    public function playStylesStore(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Creating play style...");
        try {
            DB::beginTransaction();

            $validated = $request->validate([
                'name' => 'required|string|max:255|unique:play_styles,name',
            ]);

            $playStyle = PlayStyle::create($validated);

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Play style created successfully.", ['id' => $playStyle->id]);

            return ApiResponse::success($playStyle, $this->translationService->getTranslationForApiResponse('play_style_created', 'messages'), 201);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for play style creation.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Play style creation failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Update a play style
     */
    public function playStylesUpdate(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Updating play style...", ['id' => $id]);
        try {
            DB::beginTransaction();

            $playStyle = PlayStyle::findOrFail($id);

            $validated = $request->validate([
                'name' => 'sometimes|string|max:255|unique:play_styles,name,' . $playStyle->id,
            ]);

            $playStyle->update($validated);

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Play style updated successfully.", ['id' => $id]);

            return ApiResponse::success($playStyle, $this->translationService->getTranslationForApiResponse('play_style_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Play style not found for update.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('play_style_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for play style update.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Play style update failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Delete a play style
     */
    public function playStylesDestroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting play style...", ['id' => $id]);
        try {
            DB::beginTransaction();

            $playStyle = PlayStyle::findOrFail($id);
            $playStyle->delete();

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Play style deleted successfully.", ['id' => $id]);

            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('play_style_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Play style not found for deletion.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('play_style_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Play style deletion failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Toggle team verification status by admin
     */
    public function toggleVerification($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling team verification...", ['id' => $id]);
        try {
            $team = Team::findOrFail($id);

            DB::beginTransaction();
            $team->is_team_verified_by_admin = !$team->is_team_verified_by_admin;
            $team->save();
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team verification toggled.", [
                'id' => $id,
                'is_team_verified_by_admin' => $team->is_team_verified_by_admin
            ]);

            return ApiResponse::success([
                'id' => $team->id,
                'is_team_verified_by_admin' => $team->is_team_verified_by_admin
            ], $this->translationService->getTranslationForApiResponse('team_verification_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for verification toggle.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle verification failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Toggle team active status
     */
    public function toggleActive($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling team active status...", ['id' => $id]);
        try {
            $team = Team::findOrFail($id);

            DB::beginTransaction();
            $team->is_active = !$team->is_active;
            $team->save();
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team active status toggled.", [
                'id' => $id,
                'is_active' => $team->is_active
            ]);

            return ApiResponse::success([
                'id' => $team->id,
                'is_active' => $team->is_active
            ], $this->translationService->getTranslationForApiResponse('team_active_status_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for active status toggle.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle active status failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get all team managers with pagination and filtering
     */
    public function teamManagersIndex(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch team managers process started...");
        try {
            // Validate query params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'team_id' => 'sometimes|uuid|exists:teams,id',
                'user_id' => 'sometimes|uuid|exists:users,id',
                'is_admin_approved' => 'sometimes|boolean',
                'is_active' => 'sometimes|boolean',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful for team managers list request.");

            // Build query with relationships
            $query = TeamManager::with([
                'user:id,name,email,username,avatar,bio,is_verified',
                'team:id,team_name,icon,region,is_team_verified_by_admin,is_active',
            ]);

            // Apply filters
            if ($request->filled('team_id')) {
                $query->where('team_id', $request->get('team_id'));
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->get('user_id'));
            }

            if ($request->filled('is_admin_approved')) {
                $query->where('is_admin_approved', $request->boolean('is_admin_approved'));
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            // Apply search on user name or email
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->whereHas('user', function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%")
                        ->orWhere('username', 'LIKE', "%{$search}%");
                });
            }

            // Paginate results
            $perPage = $request->get('per_page', 10);
            $teamManagers = $query->orderBy('created_at', 'desc')->paginate($perPage);

            // Group by manager (user) and attach all teams they manage
            $grouped = $teamManagers->getCollection()
                ->groupBy('user_id')
                ->map(function ($items) {
                    $first = $items->first();
                    return [
                        'user' => $first->user,
                        'teams' => $items->map(function ($tm) {
                            return [
                                'team_manager_id' => $tm->id,
                                'team_id' => $tm->team_id,
                                'team_name' => $tm->team->team_name ?? null,
                                'icon' => $tm->team->icon ?? null,
                                'region' => $tm->team->region ?? null,
                                'is_team_verified_by_admin' => $tm->team->is_team_verified_by_admin ?? false,
                                'is_active' => $tm->is_active,
                                'created_at' => $tm->created_at,
                                'updated_at' => $tm->updated_at,
                            ];
                        })->values(),
                    ];
                })->values();

            $teamManagers->setCollection($grouped);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team managers list fetched successfully.", [
                'count' => $teamManagers->total()
            ]);

            return ApiResponse::success($teamManagers, $this->translationService->getTranslationForApiResponse('team_managers_retrieved', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team managers list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch team managers failed with exception.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Toggle team manager active status
     */
    public function toggleManagerActive($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling team manager active status...", ['id' => $id]);
        try {
            $teamManager = TeamManager::with(['user:id,name,email', 'team:id,team_name'])->findOrFail($id);

            DB::beginTransaction();
            $teamManager->is_active = !$teamManager->is_active;
            $teamManager->save();
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team manager active status toggled.", [
                'id' => $id,
                'is_active' => $teamManager->is_active
            ]);

            return ApiResponse::success([
                'id' => $teamManager->id,
                'is_active' => $teamManager->is_active,
                'user' => $teamManager->user,
                'team' => $teamManager->team,
            ], $this->translationService->getTranslationForApiResponse('team_manager_active_status_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team manager not found for active status toggle.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_manager_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle manager active status failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Change manager for a team: assign given user as manager and remove existing managers
     */
    public function changeManager(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Changing team manager...");
        try {
            $data = $request->validate([
                'team_id' => 'required|uuid|exists:teams,id',
                'user_id' => 'required|uuid|exists:users,id',
                'is_admin_approved' => 'sometimes|boolean',
                'is_active' => 'sometimes|boolean',
            ]);

            DB::beginTransaction();

            // Soft-delete existing managers for this team
            TeamManager::where('team_id', $data['team_id'])->delete();

            // Create new manager entry
            $manager = TeamManager::create([
                'id' => (string) Str::uuid(),
                'team_id' => $data['team_id'],
                'user_id' => $data['user_id'],
                'is_admin_approved' => $data['is_admin_approved'] ?? true,
                'is_active' => $data['is_active'] ?? true,
            ]);

            // Reload relations for response
            $manager->load([
                'user:id,name,email,username,avatar,bio,is_verified',
                'team:id,team_name,icon,region',
            ]);

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team manager changed successfully.", [
                'team_id' => $data['team_id'],
                'user_id' => $data['user_id'],
            ]);

            return ApiResponse::success($manager, $this->translationService->getTranslationForApiResponse('team_manager_changed', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for changeManager.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team manager change failed - not found.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_manager_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Team manager change failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List team members for a given team (paginated)
     */
    public function teamMembersIndex(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch team members process started...");
        try {
            $validated = $request->validate([
                'team_id' => 'required|uuid|exists:teams,id',
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
            ]);

            $query = TeamMember::with([
                'user:id,name,email,username,avatar,bio,is_verified',
            ])->where('team_id', $validated['team_id']);

            $perPage = $request->get('per_page', 10);
            $teamMembers = $query->orderBy('created_at', 'desc')->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team members fetched successfully.", [
                'count' => $teamMembers->total()
            ]);

            return ApiResponse::success($teamMembers, $this->translationService->getTranslationForApiResponse('team_members_retrieved', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team members list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch team members failed with exception.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * View approved members (admin or manager approved) for a team
     */
    public function viewMembers($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching approved members...", ['team_id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for viewMembers.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            $members = TeamMember::with(['user:id,name,email,username,avatar,is_verified'])
                ->where('team_id', $id)
                ->where(function ($q) {
                    $q->where('is_admin_approved', true)->orWhere('is_manager_approved', true);
                })
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($member) {
                    return [
                        'id' => $member->id,
                        'user_id' => $member->user_id,
                        'user' => $member->user,
                        'is_admin_approved' => $member->is_admin_approved,
                        'is_manager_approved' => $member->is_manager_approved,
                        'joined_at' => $member->created_at,
                    ];
                });

            return ApiResponse::success(
                $members,
                $this->translationService->getTranslationForApiResponse('team_members_retrieved', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch approved members failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * View managers of a team
     */
    public function viewManagers($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching managers...", ['team_id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for viewManagers.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            $managers = TeamManager::with(['user:id,name,email,username,avatar,is_verified'])
                ->where('team_id', $id)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($manager) {
                    return [
                        'id' => $manager->id,
                        'user_id' => $manager->user_id,
                        'user' => $manager->user,
                        'is_admin_approved' => $manager->is_admin_approved,
                        'is_active' => $manager->is_active,
                        'created_at' => $manager->created_at,
                        'updated_at' => $manager->updated_at,
                    ];
                });

            return ApiResponse::success(
                $managers,
                $this->translationService->getTranslationForApiResponse('team_managers_retrieved', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch managers failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Update team details
     */
    public function update(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Updating team...", ['team_id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team update.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            // Validate request data
            $request->validate([
                'team_name' => 'sometimes|string|max:255',
                'team_description' => 'sometimes|string|max:5000',
                'team_size' => 'sometimes|integer|min:1|max:100',
                'team_is_private' => 'sometimes|boolean',
                'primary_game_id' => 'sometimes|nullable|string|max:255',
                'region' => 'sometimes|nullable|string|max:255',
                'additional_requirements' => 'sometimes|nullable|string|max:5000',
                'skill_level_ids' => 'sometimes|array',
                'skill_level_ids.*' => 'required_with:skill_level_ids|uuid|exists:skill_levels,id',
                'play_style_ids' => 'sometimes|array',
                'play_style_ids.*' => 'required_with:play_style_ids|uuid|exists:play_styles,id',
                'icon' => 'sometimes|file|image|max:5120', // up to 5MB
                'is_team_verified_by_admin' => 'sometimes|boolean',
                'is_active' => 'sometimes|boolean',
            ]);

            $data = $request->all();

            // Convert string booleans to actual booleans
            if (isset($data['team_is_private'])) {
                $data['team_is_private'] = filter_var($data['team_is_private'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
            }
            if (isset($data['is_team_verified_by_admin'])) {
                $data['is_team_verified_by_admin'] = filter_var($data['is_team_verified_by_admin'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
            }
            if (isset($data['is_active'])) {
                $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
            }

            // Handle empty primary_game_id (set to null to clear it)
            if (isset($data['primary_game_id']) && $data['primary_game_id'] === '') {
                $data['primary_game_id'] = null;
            }

            // Handle empty region (set to null to clear it)
            if (isset($data['region']) && $data['region'] === '') {
                $data['region'] = null;
            }

            // Handle icon upload if provided
            if ($request->hasFile('icon')) {
                $data['icon'] = $request->file('icon');
            }

            // Always sync skill_level_ids and play_style_ids when sent from frontend
            // This ensures old relationships are deleted and new ones are added
            if ($request->has('skill_level_ids')) {
                $skillLevelsInput = $request->input('skill_level_ids');
                // Convert empty string to empty array (will clear all relationships)
                if (is_string($skillLevelsInput) && $skillLevelsInput === '') {
                    $data['skill_level_ids'] = [];
                } elseif (is_array($skillLevelsInput)) {
                    // Filter out any empty values and ensure we have valid IDs
                    $data['skill_level_ids'] = array_filter($skillLevelsInput, function ($id) {
                        return !empty($id) && $id !== '';
                    });
                } else {
                    $data['skill_level_ids'] = [];
                }
                // Force sync by setting a flag
                $data['_force_sync_skill_levels'] = true;
            }

            if ($request->has('play_style_ids')) {
                $playStylesInput = $request->input('play_style_ids');
                // Convert empty string to empty array (will clear all relationships)
                if (is_string($playStylesInput) && $playStylesInput === '') {
                    $data['play_style_ids'] = [];
                } elseif (is_array($playStylesInput)) {
                    // Filter out any empty values and ensure we have valid IDs
                    $data['play_style_ids'] = array_filter($playStylesInput, function ($id) {
                        return !empty($id) && $id !== '';
                    });
                } else {
                    $data['play_style_ids'] = [];
                }
                // Force sync by setting a flag
                $data['_force_sync_play_styles'] = true;
            }

            // Update team using TeamsService
            $team = $this->teamsService->teamsCRUD('update', $data, $id);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team updated successfully.", ['team_id' => $id]);

            return ApiResponse::success(
                $team,
                $this->translationService->getTranslationForApiResponse('team_updated', 'messages') ?? 'Team updated successfully'
            );
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for updateTeam.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for update.", ['team_id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found', 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): updateTeam failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get team's skill levels and play styles
     */
    public function getTeamPreferences($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching team preferences...", ['team_id' => $id]);
        try {
            $validator = Validator::make(
                ['id' => $id],
                ['id' => 'required|uuid|exists:teams,id']
            );

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for team preferences.", ['errors' => $validator->errors()]);
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $validator->errors());
            }

            $team = Team::with([
                'skillLevels:id,name',
                'playStyles:id,name',
            ])->findOrFail($id);

            $response = [
                'skill_levels' => $team->skillLevels->map(function ($level) {
                    return [
                        'id' => $level->id,
                        'name' => $level->name,
                    ];
                }),
                'play_styles' => $team->playStyles->map(function ($style) {
                    return [
                        'id' => $style->id,
                        'name' => $style->name,
                    ];
                }),
            ];

            Log::info(__METHOD__ . "(" . __LINE__ . "): Team preferences fetched successfully.", ['team_id' => $id]);

            return ApiResponse::success(
                $response,
                $this->translationService->getTranslationForApiResponse('team_preferences_retrieved', 'messages') ?? 'Team preferences retrieved successfully'
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Team not found for preferences.", ['team_id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('team_not_found', 'messages') ?? 'Team not found', 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): getTeamPreferences failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List all skill levels
     */
    public function skillLevelsList()
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching skill levels list...");
        try {
            $levels = SkillLevel::select('id', 'name')->orderBy('name')->get();
            return ApiResponse::success($levels, $this->translationService->getTranslationForApiResponse('skill_levels_retrieved', 'messages') ?? 'Skill levels retrieved successfully');
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch skill levels list failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List all play styles
     */
    public function playStylesList()
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching play styles list...");
        try {
            $styles = PlayStyle::select('id', 'name')->orderBy('name')->get();
            return ApiResponse::success($styles, $this->translationService->getTranslationForApiResponse('play_styles_retrieved', 'messages') ?? 'Play styles retrieved successfully');
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch play styles list failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }
}
