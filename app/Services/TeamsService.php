<?php

namespace App\Services;

use App\Models\{Team, Game, Status, PlayStyle, SkillLevel, TeamMember, TeamManager, TeamDispute, TeamDisputeStatus};
use App\Services\Storage\S3StorageService;
use App\Helpers\TranslationHelper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class TeamsService
{
  protected TranslationService $translationService;
  protected S3StorageService $storage;

  public function __construct(TranslationService $translationService, S3StorageService $storage)
  {
    $this->translationService = $translationService;
    $this->storage = $storage;
  }

  /**
   * Get all teams with pagination, search and filtering (Admin view - all teams)
   *
   * @param array $filters - Optional filters: search, per_page, page, region, primary_game_id, team_is_private
   * @return LengthAwarePaginator
   */
  public function getAllTeams(array $filters = [])
  {
    try {
      // Build base query with all relationships
      $query = Team::with([
        'translations',
        'primaryGame.translations',
        'skillLevels',
        'playStyles',
        'managers',
        'members',
        'followers',
      ]);

      // Apply search filter on team_name and team_description
      if (!empty($filters['search'])) {
        $search = $filters['search'];
        $query->where(function ($q) use ($search) {
          $q->where('team_name', 'LIKE', "%{$search}%")
            ->orWhere('team_description', 'LIKE', "%{$search}%");
        });
      }

      // Apply region filter
      if (!empty($filters['region'])) {
        $query->where('region', $filters['region']);
      }

      // Apply primary_game_id filter
      if (!empty($filters['primary_game_id'])) {
        $query->where('primary_game_id', $filters['primary_game_id']);
      }

      // Apply team_is_private filter
      if (isset($filters['team_is_private']) && $filters['team_is_private'] !== '') {
        $query->where('team_is_private', filter_var($filters['team_is_private'], FILTER_VALIDATE_BOOLEAN));
      }

      // Order by team_name
      $query->orderBy('team_name', 'asc');

      // Paginate results
      $perPage = $filters['per_page'] ?? 10;
      $page = $filters['page'] ?? 1;

      $teams = $query->paginate($perPage, ['*'], 'page', $page);

      // Apply translations to paginated teams
      $teams->getCollection()->transform(function ($team) {
        // Ensure boolean fields are properly cast and available in response
        // Make sure these fields are visible even after translation processing
        $team->makeVisible(['is_team_verified_by_admin', 'is_active']);

        // Apply translations
        $translatedTeam = TranslationHelper::applyToModels($team);

        // Ensure boolean fields are still present after translation
        if (!isset($translatedTeam->is_team_verified_by_admin)) {
          $translatedTeam->is_team_verified_by_admin = $team->getOriginal('is_team_verified_by_admin') ?? false;
        }
        if (!isset($translatedTeam->is_active)) {
          $translatedTeam->is_active = $team->getOriginal('is_active') ?? true;
        }

        return $this->appendIconUrl($translatedTeam);
      });

      return $teams;
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching all teams - ' . $e->getMessage(), [
        'filters' => $filters,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Get all games with title search support
   *
   * @param array $filters - Optional filters: search (title only), per_page, page, all
   * @return LengthAwarePaginator|Collection
   */
  public function getAllGames(array $filters = [])
  {
    try {
      // Get Approval Required status ID to exclude
      $approvalRequiredStatus = Status::where('name', 'Approval Required')->first();
      $approvalRequiredStatusId = $approvalRequiredStatus?->id;

      // Build base query with relationships
      $query = Game::with([
        'translations',
        'features.translations',
        'images.translations',
        'genres.translations',
        'networks.translations',
        'platforms.translations',
        'socials.translations',
        'status.translations',
        'tags'
      ])
        ->when($approvalRequiredStatusId, function ($q) use ($approvalRequiredStatusId) {
          return $q->where('status_id', '!=', $approvalRequiredStatusId);
        });

      // Apply search filter (only on title)
      if (!empty($filters['search'])) {
        TranslationHelper::applySearch($query, $filters['search'], ['title']);
      }

      // Order by title
      $query->orderBy('title', 'asc');

      // Return all or paginated results
      if (!empty($filters['all']) && $filters['all'] === true) {
        $games = $query->get();

        // Apply translations to all games
        $games->each(function ($game) {
          $this->applyGameTranslations($game);
        });

        return $games;
      }

      // Paginate results
      $perPage = $filters['per_page'] ?? 20;
      $page = $filters['page'] ?? 1;

      $games = $query->paginate($perPage, ['*'], 'page', $page);

      // Apply translations to paginated games
      $games->getCollection()->each(function ($game) {
        $this->applyGameTranslations($game);
      });

      return $games;
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching games - ' . $e->getMessage(), [
        'filters' => $filters,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Apply translations to game and its relationships
   *
   * @param Game $game
   * @return void
   */
  private function applyGameTranslations($game)
  {
    $game->applyTranslations();
    $relations = ['features', 'images', 'genres', 'networks', 'platforms', 'socials'];

    foreach ($relations as $relation) {
      if ($game->$relation) {
        $game->$relation->each->applyTranslations();
      }
    }

    if ($game->status) {
      $game->status->applyTranslations();
    }
  }


  /**
   * Append presigned URL for team icon if present
   */
  public function appendIconUrl($team)
  {
    if (!$team) {
      return $team;
    }

    $isArray = is_array($team);
    $iconPath = $isArray
      ? ($team['icon'] ?? null)
      : ($team->icon ?? null);

    if (!empty($iconPath)) {
      try {
        $presigned = $this->storage->presignedDownloadUrl(
          $iconPath,
          config('app.aws_temp_url_expires', 3600)
        );
        if ($isArray) {
          $team['icon'] = $presigned;
        } else {
          $team->icon = $presigned;
        }
      } catch (\Throwable $e) {
        Log::warning("Failed to generate presigned URL for team icon: {$iconPath}", [
          'error' => $e->getMessage()
        ]);
        if ($isArray) {
          $team['icon'] = null;
        } else {
          $team->icon = null;
        }
      }
    } else {
      if ($isArray) {
        $team['icon'] = null;
      } else {
        $team->icon = null;
      }
    }

    return $team;
  }

  /**
   * Append icon URLs to a collection of teams
   */
  public function appendIconUrlToCollection($collection)
  {
    if (!$collection) {
      return $collection;
    }
    return $collection->map(function ($team) {
      return $this->appendIconUrl($team);
    });
  }

  /**
   * Append presigned URL for user avatar if present
   */
  public function appendAvatarUrl($user)
  {
    if (!$user) {
      return $user;
    }

    $isArray = is_array($user);
    $avatarPath = $isArray
      ? ($user['avatar'] ?? null)
      : ($user->avatar ?? null);

    if (!empty($avatarPath)) {
      try {
        $presigned = $this->storage->presignedDownloadUrl(
          $avatarPath,
          config('app.aws_temp_url_expires', 3600)
        );
        if ($isArray) {
          $user['avatar'] = $presigned;
        } else {
          $user->avatar = $presigned;
        }
      } catch (\Throwable $e) {
        Log::warning("Failed to generate presigned URL for user avatar: {$avatarPath}", [
          'error' => $e->getMessage()
        ]);
        if ($isArray) {
          $user['avatar'] = null;
        } else {
          $user->avatar = null;
        }
      }
    } else {
      if ($isArray) {
        $user['avatar'] = null;
      } else {
        $user->avatar = null;
      }
    }

    return $user;
  }

  /**
   * Get team by ID or slug with all relationships and formatted data
   *
   * @param string $identifier - Team ID (UUID) or slug
   * @param string|null $userId - Optional authenticated user ID to check if user is member and manager
   * @return array
   */
  public function getTeamByIdOrSlug(string $identifier, ?string $userId = null): array
  {
    $query = Team::with([
      // 'translations',
      'primaryGame:id,title',
      'skillLevels:id,name',
      'playStyles:id,name',
      'managers' => function ($q) {
        $q->select('users.id', 'name', 'email', 'username', 'avatar', 'is_verified', 'reward_points', 'level_id')
          ->with('level:id,name,from_points,to_points')
          ->withPivot('id', 'is_admin_approved', 'is_active', 'created_at');
      },
      'members.user' => function ($q) {
        $q->select('users.id', 'name', 'email', 'username', 'avatar', 'is_verified', 'reward_points', 'level_id')
          ->with('level:id,name,from_points,to_points');
      },
    ]);

    $team = Str::isUuid($identifier)
      ? $query->where('id', $identifier)->firstOrFail()
      : $query->where('slug', $identifier)->firstOrFail();


    // $team->applyTranslations();

    $totalMembers = TeamMember::where('team_id', $team->id)
      ->where('is_admin_approved', true)
      ->where('is_manager_approved', true)
      ->count();

    // Check if authenticated user is both member and manager
    $isUserMemberAndManager = false;
    if ($userId) {
      $isManager = TeamManager::where('team_id', $team->id)
        ->where('user_id', $userId)
        ->whereNull('deleted_at')
        ->exists();
      
      $isMember = TeamMember::where('team_id', $team->id)
        ->where('user_id', $userId)
        ->where(function ($q) {
          $q->where('is_admin_approved', true)
            ->orWhere('is_manager_approved', true);
        })
        ->exists();
      
      $isUserMemberAndManager = $isManager && $isMember;
    }

    $managers = $team->managers->map(function ($manager) {
      // Get platform level information
      $levelInfo = null;
      if ($manager->level) {
        $level = $manager->level;
        $level->applyTranslations();
        $levelInfo = [
          'id' => $level->id,
          'name' => $level->name,
          'from_points' => $level->from_points,
          'to_points' => $level->to_points,
        ];
      }

      // Convert avatar to S3 URL
      $managerData = [
        'id' => $manager->id,
        'name' => $manager->name,
        'email' => $manager->email,
        'username' => $manager->username,
        'avatar' => $manager->avatar,
        'is_verified' => $manager->is_verified ?? false,
        'personal_score' => $manager->reward_points ?? 0,
        'platform_level' => $levelInfo,
        'pivot' => $manager->pivot ? [
          'id' => $manager->pivot->id,
          'is_admin_approved' => (bool) $manager->pivot->is_admin_approved,
          'is_active' => (bool) ($manager->pivot->is_active ?? false),
          'created_at' => $manager->pivot->created_at,
        ] : null,
      ];
      
      // Convert avatar path to S3 URL
      $managerData = $this->appendAvatarUrl($managerData);
      
      return $managerData;
    });

    $members = $team->members->map(function ($member) {
      // Get platform level information
      $levelInfo = null;
      if ($member->user && $member->user->level) {
        $level = $member->user->level;
        $level->applyTranslations();
        $levelInfo = [
          'id' => $level->id,
          'name' => $level->name,
          'from_points' => $level->from_points,
          'to_points' => $level->to_points,
        ];
      }

      $memberData = [
        'id' => $member->id,
        'user_id' => $member->user_id,
        'is_admin_approved' => $member->is_admin_approved,
        'is_manager_approved' => $member->is_manager_approved,
        'created_at' => $member->created_at,
        'user' => $member->user ? [
          'id' => $member->user->id,
          'name' => $member->user->name,
          'email' => $member->user->email,
          'username' => $member->user->username,
          'avatar' => $member->user->avatar,
          'is_verified' => $member->user->is_verified ?? false,
          'personal_score' => $member->user->reward_points ?? 0,
          'platform_level' => $levelInfo,
        ] : null,
      ];
      
      // Convert avatar path to S3 URL for user
      if ($memberData['user']) {
        $memberData['user'] = $this->appendAvatarUrl($memberData['user']);
      }
      
      return $memberData;
    });

    $response = [
      'id' => $team->id,
      'slug' => $team->slug,
      'team_name' => $team->team_name,
      'team_description' => $team->getAttribute('team_description'),
      'primary_game' => $team->primaryGame,
      'region' => $team->getAttribute('region'),
      'team_size' => $team->team_size,
      'team_is_private' => $team->team_is_private,
      'is_team_verified_by_admin' => $team->is_team_verified_by_admin,
      'is_active' => $team->is_active,
      'skill_levels' => $team->skillLevels,
      'play_styles' => $team->playStyles,
      'icon' => $team->icon,
      'total_members' => $totalMembers,
      'total_managers' => $team->managers->count(),
      'total_followers' => $team->followers()->count(),
      'is_user_member_and_manager' => $isUserMemberAndManager,
      'managers' => $managers,
      'members' => $members,
      'created_at' => $team->created_at,
      'updated_at' => $team->updated_at,
      'additional_requirements' => $team->additional_requirements,
    ];


    return $this->appendIconUrl($response);
  }


  /**
   * Teams CRUD - Unified function with switch case for all CRUD operations
   *
   * @param string $task - 'create', 'read', 'update', 'delete'
   * @param array $data - Data for the operation
   * @param string|null $id - Team ID (required for read, update, delete)
   * @return mixed
   */
  public function teamsCRUD(string $task, array $data = [], ?string $id = null)
  {
    DB::beginTransaction();
    try {
      switch (strtolower($task)) {
        case 'create':
          // Validate team_name is unique
          if (isset($data['team_name'])) {
            $existingTeam = Team::where('team_name', $data['team_name'])
              ->whereNull('deleted_at')
              ->first();

            if ($existingTeam) {
              throw new \Exception('Team name already exists. Please choose a different name.');
            }
          }

          // Handle icon upload if provided
          if (isset($data['icon']) && $data['icon'] instanceof UploadedFile) {
            $iconPath = $this->storage->putFile('teams/icons', $data['icon']);
            $data['icon'] = $iconPath;
          }

          // Generate slug from team_name if not provided
          if (!isset($data['slug']) && isset($data['team_name'])) {
            $data['slug'] = $this->generateUniqueSlug($data['team_name']);
          }

          // Extract user_id (creator) before creating team
          $creatorUserId = $data['user_id'] ?? null;
          unset($data['user_id']);

          $team = Team::create($data);

          // Handle relationships if provided
          if (isset($data['skill_level_ids'])) {
            $team->skillLevels()->sync($data['skill_level_ids']);
          }
          if (isset($data['play_style_ids'])) {
            $team->playStyles()->sync($data['play_style_ids']);
          }

          // Automatically add creator as team manager with is_admin_approved = false
          if ($creatorUserId) {
            $team->managers()->attach([
              $creatorUserId => [
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'is_admin_approved' => false
              ]
            ]);
          }

          DB::commit();
          return $this->appendIconUrl(
            $team->fresh(['translations', 'primaryGame', 'skillLevels', 'playStyles', 'managers'])
          );

        case 'update':
          if (!$id) {
            throw new \Exception('Team ID is required for update operation');
          }
          $team = Team::findOrFail($id);

          // Validate team_name is unique (excluding current team)
          if (isset($data['team_name']) && $data['team_name'] !== $team->team_name) {
            $existingTeam = Team::where('team_name', $data['team_name'])
              ->where('id', '!=', $id)
              ->whereNull('deleted_at')
              ->first();

            if ($existingTeam) {
              throw new \Exception('Team name already exists. Please choose a different name.');
            }
          }

          // Extract relationship data
          $skillLevelIds = $data['skill_level_ids'] ?? null;
          $playStyleIds = $data['play_style_ids'] ?? null;
          $forceSyncSkillLevels = $data['_force_sync_skill_levels'] ?? false;
          $forceSyncPlayStyles = $data['_force_sync_play_styles'] ?? false;

          // Remove relationship keys from data array
          unset($data['skill_level_ids'], $data['play_style_ids'], $data['_force_sync_skill_levels'], $data['_force_sync_play_styles']);

          // Handle icon upload if provided
          if (isset($data['icon'])) {
            if ($data['icon'] instanceof UploadedFile) {
              // Delete old icon if exists
              if ($team->icon) {
                try {
                  $this->storage->delete($team->icon);
                } catch (\Throwable $e) {
                  Log::warning("Failed to delete old team icon from S3: {$team->icon}");
                }
              }
              // Upload new icon
              $iconPath = $this->storage->putFile('teams/icons', $data['icon']);
              $data['icon'] = $iconPath;
            }
            // If it's a string (existing path), keep it as is
          }

          // Regenerate slug when team_name is updated
          if (isset($data['team_name'])) {
            $data['slug'] = $this->generateUniqueSlug($data['team_name'], $team->id);
          }

          // Update team data
          $team->update($data);

          // Always sync relationships when explicitly sent from frontend
          // First delete all existing, then insert new ones
          if ($skillLevelIds !== null || $forceSyncSkillLevels) {
            // Normalize to array and filter out empty values
            $skillLevelIdsArray = is_array($skillLevelIds)
              ? array_values(array_filter($skillLevelIds, function ($id) {
                return !empty($id) && $id !== '';
              }))
              : [];

            $oldCount = $team->skillLevels()->count();
            // Use skill_levels.id to avoid ambiguity with team_skill_levels.id
            $oldIds = $team->skillLevels()->pluck('skill_levels.id')->toArray();

            Log::info("Updating skill levels - deleting all existing first", [
              'team_id' => $id,
              'old_count' => $oldCount,
              'old_ids' => $oldIds,
              'new_ids' => $skillLevelIdsArray,
              'new_count' => count($skillLevelIdsArray)
            ]);

            // Step 1: Delete all existing skill level relationships
            $team->skillLevels()->detach();

            // Step 2: Insert new skill level relationships
            if (!empty($skillLevelIdsArray)) {
              $team->skillLevels()->attach($skillLevelIdsArray);
            }

            // Clear relationship cache to force reload
            $team->unsetRelation('skillLevels');

            Log::info("Skill levels updated successfully", [
              'team_id' => $id,
              'final_count' => $team->skillLevels()->count()
            ]);
          }

          if ($playStyleIds !== null || $forceSyncPlayStyles) {
            // Normalize to array and filter out empty values
            $playStyleIdsArray = is_array($playStyleIds)
              ? array_values(array_filter($playStyleIds, function ($id) {
                return !empty($id) && $id !== '';
              }))
              : [];

            $oldCount = $team->playStyles()->count();
            // Use play_styles.id to avoid ambiguity with team_play_styles.id
            $oldIds = $team->playStyles()->pluck('play_styles.id')->toArray();

            Log::info("Updating play styles - deleting all existing first", [
              'team_id' => $id,
              'old_count' => $oldCount,
              'old_ids' => $oldIds,
              'new_ids' => $playStyleIdsArray,
              'new_count' => count($playStyleIdsArray)
            ]);

            // Step 1: Delete all existing play style relationships
            $team->playStyles()->detach();

            // Step 2: Insert new play style relationships
            if (!empty($playStyleIdsArray)) {
              $team->playStyles()->attach($playStyleIdsArray);
            }

            // Clear relationship cache to force reload
            $team->unsetRelation('playStyles');

            Log::info("Play styles updated successfully", [
              'team_id' => $id,
              'final_count' => $team->playStyles()->count()
            ]);
          }

          DB::commit();

          // Return fresh team data with all relationships loaded from database
          // Query completely fresh from database to bypass any model caching
          $freshTeam = (new Team())->newQuery()
            ->with([
              'translations',
              'primaryGame:id,title',
              'skillLevels:id,name',
              'playStyles:id,name',
            ])
            ->where('id', $id)
            ->firstOrFail();

          // Force reload relationships to ensure fresh data
          $freshTeam->load([
            'skillLevels:id,name',
            'playStyles:id,name',
            'primaryGame:id,title',
          ]);

          Log::info("Returning fresh team data", [
            'team_id' => $id,
            'skill_levels_count' => $freshTeam->skillLevels->count(),
            'play_styles_count' => $freshTeam->playStyles->count(),
          ]);

          return $this->appendIconUrl($freshTeam);

        case 'delete':
          if (!$id) {
            throw new \Exception('Team ID is required for delete operation');
          }
          $team = Team::findOrFail($id);

          // Delete icon from S3 if exists
          if ($team->icon) {
            try {
              $this->storage->delete($team->icon);
            } catch (\Throwable $e) {
              Log::warning("Failed to delete team icon from S3: {$team->icon}");
            }
          }

          $team->delete();
          DB::commit();
          return true;

        default:
          throw new \Exception("Invalid task: {$task}. Valid tasks are: create, read, update, delete");
      }
    } catch (\Exception $e) {
      DB::rollBack();
      Log::error("TeamsService: Error in teamsCRUD ({$task}) - " . $e->getMessage(), [
        'task' => $task,
        'id' => $id,
        'data' => $data
      ]);
      throw $e;
    }
  }

  /**
   * Generate a unique slug for a team, optionally ignoring a specific team ID.
   */
  private function generateUniqueSlug(string $name, ?string $ignoreId = null): string
  {
    $base = Str::slug($name);
    $slug = $base ?: (string) Str::uuid();
    $counter = 1;

    while (
      Team::withTrashed()
      ->where('slug', $slug)
      ->when($ignoreId, fn($q) => $q->where('id', '!=', $ignoreId))
      ->exists()
    ) {
      $slug = $base . '-' . $counter++;
    }

    return $slug;
  }

  /**
   * PlayStyle CRUD - Unified function with switch case for all CRUD operations
   *
   * @param string $task - 'create', 'read', 'update', 'delete'
   * @param array $data - Data for the operation
   * @param string|null $id - PlayStyle ID (required for read, update, delete)
   * @return mixed
   */
  public function playerstyle_crud(string $task, array $data = [], ?string $id = null)
  {
    DB::beginTransaction();
    try {
      switch (strtolower($task)) {
        case 'create':
          $playStyle = PlayStyle::create($data);
          DB::commit();
          return $playStyle->fresh();

        case 'read':
          if (!$id) {
            throw new \Exception('PlayStyle ID is required for read operation');
          }
          $playStyle = PlayStyle::with('teams')->findOrFail($id);
          DB::commit();
          return $playStyle;

        case 'update':
          if (!$id) {
            throw new \Exception('PlayStyle ID is required for update operation');
          }
          $playStyle = PlayStyle::findOrFail($id);
          $playStyle->update($data);
          DB::commit();
          return $playStyle->fresh(['teams']);

        case 'delete':
          if (!$id) {
            throw new \Exception('PlayStyle ID is required for delete operation');
          }
          $playStyle = PlayStyle::findOrFail($id);
          $playStyle->delete();
          DB::commit();
          return true;

        case 'list':
          // List all play styles with optional search by name (no pagination, returns full list)
          $query = PlayStyle::query();

          if (!empty($data['search'])) {
            $query->where('name', 'LIKE', '%' . $data['search'] . '%');
          }

          $playStyles = $query->with('teams')->orderBy('name', 'asc')->get();
          DB::commit();
          return $playStyles;

        default:
          throw new \Exception("Invalid task: {$task}. Valid tasks are: create, read, update, delete, list");
      }
    } catch (\Exception $e) {
      DB::rollBack();
      Log::error("TeamsService: Error in playerstyle_crud ({$task}) - " . $e->getMessage(), [
        'task' => $task,
        'id' => $id,
        'data' => $data
      ]);
      throw $e;
    }
  }

  /**
   * SkillLevel CRUD - Unified function with switch case for all CRUD operations
   *
   * @param string $task - 'create', 'read', 'update', 'delete'
   * @param array $data - Data for the operation
   * @param string|null $id - SkillLevel ID (required for read, update, delete)
   * @return mixed
   */
  public function skill_level_crud(string $task, array $data = [], ?string $id = null)
  {
    DB::beginTransaction();
    try {
      switch (strtolower($task)) {
        case 'create':
          $skillLevel = SkillLevel::create($data);
          DB::commit();
          return $skillLevel->fresh();

        case 'read':
          if (!$id) {
            throw new \Exception('SkillLevel ID is required for read operation');
          }
          $skillLevel = SkillLevel::with('teams')->findOrFail($id);
          DB::commit();
          return $skillLevel;

        case 'update':
          if (!$id) {
            throw new \Exception('SkillLevel ID is required for update operation');
          }
          $skillLevel = SkillLevel::findOrFail($id);
          $skillLevel->update($data);
          DB::commit();
          return $skillLevel->fresh(['teams']);

        case 'delete':
          if (!$id) {
            throw new \Exception('SkillLevel ID is required for delete operation');
          }
          $skillLevel = SkillLevel::findOrFail($id);
          $skillLevel->delete();
          DB::commit();
          return true;

        case 'list':
          // List all skill levels with optional search by name (no pagination, returns full list)
          $query = SkillLevel::query();

          if (!empty($data['search'])) {
            $query->where('name', 'LIKE', '%' . $data['search'] . '%');
          }

          $skillLevels = $query->with('teams')->orderBy('name', 'asc')->get();
          DB::commit();
          return $skillLevels;

        default:
          throw new \Exception("Invalid task: {$task}. Valid tasks are: create, read, update, delete, list");
      }
    } catch (\Exception $e) {
      DB::rollBack();
      Log::error("TeamsService: Error in skill_level_crud ({$task}) - " . $e->getMessage(), [
        'task' => $task,
        'id' => $id,
        'data' => $data
      ]);
      throw $e;
    }
  }

  /**
   * Get pending join requests for a specific team
   * Returns TeamMember records where is_admin_approved = false AND is_manager_approved = false
   *
   * @param string $teamId - Team UUID
   * @return array - Formatted array with team_id, pending_requests, and total_pending
   */
  public function getPendingJoinRequestsByTeamId(string $teamId): array
  {
    try {
      // Get team info
      $team = Team::with(['primaryGame:id,title'])
        ->where('id', $teamId)
        ->firstOrFail();

      $team->applyTranslations();

      // Get pending join requests for the team
      // Pending means: is_manager_approved = false AND is_admin_approved = false
      $pendingRequests = TeamMember::where('team_id', $teamId)
        ->where('is_manager_approved', false)
        ->where('is_admin_approved', false)
        ->with(['user' => function ($query) {
          $query->select('id', 'name', 'email', 'username', 'avatar', 'bio', 'is_verified');
        }])
        ->orderBy('created_at', 'desc')
        ->get();

      // Format the response to match the expected structure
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
          // Append presigned URL for avatar
          $userData = $this->appendAvatarUrl($userData);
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

      $pendingCount = $formattedRequests->count();

      return [
        'teams' => [
          [
            'team_id' => $team->id,
            'team_name' => $team->getAttribute('team_name'),
            'team_description' => $team->getAttribute('team_description'),
            'icon' => $team->icon,
            'primary_game' => $team->primaryGame ? [
              'id' => $team->primaryGame->id,
              'name' => $team->primaryGame->getAttribute('title') ?? null,
            ] : null,
            'pending_requests_count' => $pendingCount,
            'pending_requests' => $formattedRequests,
          ],
        ],
        'statistics' => [
          'total_teams' => 1,
          'total_pending_users' => $pendingCount,
          'team_wise_counts' => [
            [
              'team_id' => $team->id,
              'team_name' => $team->getAttribute('team_name'),
              'pending_count' => $pendingCount,
            ],
          ],
        ],
      ];
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching pending join requests by team ID - ' . $e->getMessage(), [
        'team_id' => $teamId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Check if a user is a manager of a specific team
   *
   * @param string $userId - User UUID
   * @param string $teamId - Team UUID
   * @return bool - True if user is a manager, false otherwise
   */
  public function isUserManagerOfTeam(string $userId, string $teamId): bool
  {
    try {
      return TeamManager::where('team_id', $teamId)
        ->where('user_id', $userId)
        ->whereNull('deleted_at')
        ->exists();
    } catch (\Exception $e) {
      Log::error('TeamsService: Error checking if user is manager - ' . $e->getMessage(), [
        'user_id' => $userId,
        'team_id' => $teamId,
        'trace' => $e->getTraceAsString()
      ]);
      return false;
    }
  }

  /**
   * Approve a join request by manager
   * Sets is_manager_approved to true for the given member_id
   *
   * @param string $memberId - TeamMember UUID
   * @param string $managerUserId - Manager's User UUID
   * @return array - Formatted response with member details
   * @throws \Exception
   */
  public function approveJoinRequestByManager(string $memberId, string $managerUserId): array
  {
    try {
      // Get the team member record
      $teamMember = TeamMember::where('id', $memberId)->first();

      if (!$teamMember) {
        throw new \Exception('Join request not found');
      }

      // Check if the user is a manager of this team
      if (!$this->isUserManagerOfTeam($managerUserId, $teamMember->team_id)) {
        throw new \Exception('User is not a manager of this team');
      }

      // Update is_manager_approved to true
      $teamMember->is_manager_approved = true;
      $teamMember->save();

      // Load user relationship for response
      $teamMember->load(['user' => function ($query) {
        $query->select('id', 'name', 'email', 'username', 'avatar', 'bio', 'is_verified');
      }]);

      $response = [
        'id' => $teamMember->id,
        'team_id' => $teamMember->team_id,
        'user_id' => $teamMember->user_id,
        'user' => $teamMember->user ? [
          'id' => $teamMember->user->id,
          'name' => $teamMember->user->name,
          'email' => $teamMember->user->email,
          'username' => $teamMember->user->username,
          'avatar' => $teamMember->user->avatar,
          'bio' => $teamMember->user->bio,
          'is_verified' => $teamMember->user->is_verified ?? false,
        ] : null,
        'is_admin_approved' => $teamMember->is_admin_approved,
        'is_manager_approved' => $teamMember->is_manager_approved,
        'updated_at' => $teamMember->updated_at,
      ];

      Log::info('Join request approved by manager', [
        'member_id' => $teamMember->id,
        'team_id' => $teamMember->team_id,
        'user_id' => $teamMember->user_id,
        'manager_id' => $managerUserId,
      ]);

      return $response;
    } catch (\Exception $e) {
      Log::error('TeamsService: Error approving join request - ' . $e->getMessage(), [
        'member_id' => $memberId,
        'manager_user_id' => $managerUserId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Reject a join request by manager (hard delete)
   * Permanently deletes the TeamMember record from database
   *
   * @param string $memberId - TeamMember UUID
   * @param string $managerUserId - Manager's User UUID
   * @return array - Success response with deleted member info
   * @throws \Exception
   */
  public function rejectJoinRequestByManager(string $memberId, string $managerUserId): array
  {
    try {
      // Get the team member record
      $teamMember = TeamMember::where('id', $memberId)->first();

      if (!$teamMember) {
        throw new \Exception('Join request not found');
      }

      // Check if the user is a manager of this team
      if (!$this->isUserManagerOfTeam($managerUserId, $teamMember->team_id)) {
        throw new \Exception('User is not a manager of this team');
      }

      // Get member info before deletion for response
      $memberInfo = [
        'id' => $teamMember->id,
        'team_id' => $teamMember->team_id,
        'user_id' => $teamMember->user_id,
      ];

      // Hard delete the record (permanently delete from database)
      $teamMember->delete();

      Log::info('Join request rejected and hard deleted by manager', [
        'member_id' => $memberInfo['id'],
        'team_id' => $memberInfo['team_id'],
        'user_id' => $memberInfo['user_id'],
        'manager_id' => $managerUserId,
      ]);

      return $memberInfo;
    } catch (\Exception $e) {
      Log::error('TeamsService: Error rejecting join request - ' . $e->getMessage(), [
        'member_id' => $memberId,
        'manager_user_id' => $managerUserId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Get all dispute statuses
   *
   * @return array
   */
  public function getDisputeStatuses(): array
  {
    try {
      $statuses = TeamDisputeStatus::orderBy('name', 'asc')->get();

      return $statuses->map(function ($status) {
        $status->applyTranslations();
        return [
          'id' => $status->id,
          'name' => $status->getAttribute('name'),
          'display_name' => $status->getAttribute('display_name'),
          'description' => $status->getAttribute('description'),
        ];
      })->toArray();
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching dispute statuses - ' . $e->getMessage(), [
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Get disputes for a team
   *
   * @param string $teamId - Team UUID
   * @return array
   */
  public function getDisputesByTeamId(string $teamId): array
  {
    try {
      $disputes = TeamDispute::where('team_id', $teamId)
        ->with(['reporter:id,name,email,username,avatar', 'status', 'team:id,team_name'])
        ->orderBy('created_at', 'desc')
        ->get();

      $formattedDisputes = $disputes->map(function ($dispute) {
        $dispute->status->applyTranslations();
        $reporter = $dispute->reporter;
        if ($reporter && $reporter->avatar) {
          $reporterData = [
            'id' => $reporter->id,
            'name' => $reporter->name,
            'email' => $reporter->email,
            'username' => $reporter->username,
            'avatar' => $reporter->avatar,
          ];
          $reporterData = $this->appendAvatarUrl($reporterData);
        } else {
          $reporterData = $reporter ? [
            'id' => $reporter->id,
            'name' => $reporter->name,
            'email' => $reporter->email,
            'username' => $reporter->username,
            'avatar' => null,
          ] : null;
        }

        return [
          'id' => $dispute->id,
          'team_id' => $dispute->team_id,
          'subject' => $dispute->subject,
          'description' => $dispute->description,
          'state' => $dispute->state,
          'status' => [
            'id' => $dispute->status->id,
            'name' => $dispute->status->getAttribute('name'),
            'display_name' => $dispute->status->getAttribute('display_name'),
          ],
          'reported_by' => $reporterData ? $reporterData['name'] : 'Unknown',
          'reporter' => $reporterData,
          'created_at' => $dispute->created_at,
          'updated_at' => $dispute->updated_at,
        ];
      });

      return $formattedDisputes->toArray();
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching disputes by team ID - ' . $e->getMessage(), [
        'team_id' => $teamId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Create a new dispute
   *
   * @param array $data - Contains: team_id, reported_by, subject, description, status_id
   * @return array
   */
  public function createDispute(array $data): array
  {
    try {
      $dispute = TeamDispute::create([
        'team_id' => $data['team_id'],
        'reported_by' => $data['reported_by'],
        'subject' => $data['subject'],
        'description' => $data['description'] ?? null,
        'status_id' => $data['status_id'],
        'state' => $data['state'] ?? 'open',
      ]);

      $dispute->load(['reporter:id,name,email,username,avatar', 'status', 'team:id,team_name']);
      $dispute->status->applyTranslations();

      $reporter = $dispute->reporter;
      if ($reporter && $reporter->avatar) {
        $reporterData = [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => $reporter->avatar,
        ];
        $reporterData = $this->appendAvatarUrl($reporterData);
      } else {
        $reporterData = $reporter ? [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => null,
        ] : null;
      }

      return [
        'id' => $dispute->id,
        'team_id' => $dispute->team_id,
        'subject' => $dispute->subject,
        'description' => $dispute->description,
        'state' => $dispute->state,
        'status' => [
          'id' => $dispute->status->id,
          'name' => $dispute->status->getAttribute('name'),
          'display_name' => $dispute->status->getAttribute('display_name'),
        ],
        'reported_by' => $reporterData ? $reporterData['name'] : 'Unknown',
        'reporter' => $reporterData,
        'created_at' => $dispute->created_at,
        'updated_at' => $dispute->updated_at,
      ];
    } catch (\Exception $e) {
      Log::error('TeamsService: Error creating dispute - ' . $e->getMessage(), [
        'data' => $data,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Get dispute by ID
   *
   * @param string $disputeId - Dispute UUID
   * @return array
   */
  public function getDisputeById(string $disputeId): array
  {
    try {
      $dispute = TeamDispute::with(['reporter:id,name,email,username,avatar', 'status', 'team:id,team_name'])
        ->findOrFail($disputeId);

      $dispute->status->applyTranslations();

      $reporter = $dispute->reporter;
      if ($reporter && $reporter->avatar) {
        $reporterData = [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => $reporter->avatar,
        ];
        $reporterData = $this->appendAvatarUrl($reporterData);
      } else {
        $reporterData = $reporter ? [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => null,
        ] : null;
      }

      return [
        'id' => $dispute->id,
        'team_id' => $dispute->team_id,
        'subject' => $dispute->subject,
        'description' => $dispute->description,
        'state' => $dispute->state,
        'status' => [
          'id' => $dispute->status->id,
          'name' => $dispute->status->getAttribute('name'),
          'display_name' => $dispute->status->getAttribute('display_name'),
        ],
        'reported_by' => $reporterData ? $reporterData['name'] : 'Unknown',
        'reporter' => $reporterData,
        'created_at' => $dispute->created_at,
        'updated_at' => $dispute->updated_at,
      ];
    } catch (\Exception $e) {
      Log::error('TeamsService: Error fetching dispute by ID - ' . $e->getMessage(), [
        'dispute_id' => $disputeId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Update dispute
   *
   * @param string $disputeId - Dispute UUID
   * @param array $data - Contains: subject, description, status_id, state (optional)
   * @return array
   */
  public function updateDispute(string $disputeId, array $data): array
  {
    try {
      $dispute = TeamDispute::findOrFail($disputeId);

      $updateData = [];
      if (isset($data['subject'])) {
        $updateData['subject'] = $data['subject'];
      }
      if (isset($data['description'])) {
        $updateData['description'] = $data['description'];
      }
      if (isset($data['status_id'])) {
        $updateData['status_id'] = $data['status_id'];
      }
      if (isset($data['state'])) {
        $updateData['state'] = $data['state'];
      }

      $dispute->update($updateData);
      $dispute->load(['reporter:id,name,email,username,avatar', 'status', 'team:id,team_name']);
      $dispute->status->applyTranslations();

      $reporter = $dispute->reporter;
      if ($reporter && $reporter->avatar) {
        $reporterData = [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => $reporter->avatar,
        ];
        $reporterData = $this->appendAvatarUrl($reporterData);
      } else {
        $reporterData = $reporter ? [
          'id' => $reporter->id,
          'name' => $reporter->name,
          'email' => $reporter->email,
          'username' => $reporter->username,
          'avatar' => null,
        ] : null;
      }

      return [
        'id' => $dispute->id,
        'team_id' => $dispute->team_id,
        'subject' => $dispute->subject,
        'description' => $dispute->description,
        'state' => $dispute->state,
        'status' => [
          'id' => $dispute->status->id,
          'name' => $dispute->status->getAttribute('name'),
          'display_name' => $dispute->status->getAttribute('display_name'),
        ],
        'reported_by' => $reporterData ? $reporterData['name'] : 'Unknown',
        'reporter' => $reporterData,
        'created_at' => $dispute->created_at,
        'updated_at' => $dispute->updated_at,
      ];
    } catch (\Exception $e) {
      Log::error('TeamsService: Error updating dispute - ' . $e->getMessage(), [
        'dispute_id' => $disputeId,
        'data' => $data,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }

  /**
   * Delete dispute (soft delete)
   *
   * @param string $disputeId - Dispute UUID
   * @return bool
   */
  public function deleteDispute(string $disputeId): bool
  {
    try {
      $dispute = TeamDispute::findOrFail($disputeId);
      $dispute->delete(); // Soft delete

      Log::info('Dispute deleted', [
        'dispute_id' => $disputeId,
      ]);

      return true;
    } catch (\Exception $e) {
      Log::error('TeamsService: Error deleting dispute - ' . $e->getMessage(), [
        'dispute_id' => $disputeId,
        'trace' => $e->getTraceAsString()
      ]);
      throw $e;
    }
  }
}
