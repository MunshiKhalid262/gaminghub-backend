<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Constants\Role as RoleConstant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens, SoftDeletes, HasUuid, Translatable;



    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'email_verified_at',
        'phone',
        'avatar',
        'status',
        'level_id',
        'updated_by',
        'username',
        'dob',
        'country',
        'bio',
        'reward_points',
        'cover',
        'website',
        'discord_url',
        'twitter_url',
        'instagram_url',
        'auth_type',
        'google_id',
        'is_guest',
        'is_verified',
        'is_live',
        'twitch_is_live',
        'twitch_stream_id',
        'followers_count',
        'following_count',
        'league_id',
        'last_logged_in',
    ];

    protected $translatable = [
        'name',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::created(function (User $user) {
            if (!empty($user->role)) {
                $role = Role::where('name', $user->role)->first();
                if ($role) {
                    $user->roles()->syncWithoutDetaching([$role->id]);
                }
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_logged_in' => 'datetime',
            'password' => 'hashed',
            'is_live' => 'boolean',
            'twitch_is_live' => 'boolean',
        ];
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'user_tag_mappings');
    }

    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class);
    }

    // Users that this user follows
    public function following()
    {
        return $this->belongsToMany(User::class, 'user_follows', 'user_id', 'creator_id')
            ->withTimestamps();
    }

    // Followers of this user
    public function followers()
    {
        return $this->belongsToMany(User::class, 'user_follows', 'creator_id', 'user_id')
            ->withTimestamps();
    }

    // Posts by the user
    public function posts()
    {
        return $this->hasMany(ContentItem::class, 'user_id')->where('status', 'active');
    }

    /**
     * Get the level that belongs to the user.
     */
    public function level()
    {
        return $this->belongsTo(Level::class);
    }

    /**
     * Get user's level information including id, name, from_points, and to_points.
     * 
     * @return array|null Returns level data or null if no level is assigned
     */
    public function getLevelInfo(): ?array
    {
        if (!$this->level_id) {
            return null;
        }

        // Load level relationship if not already loaded
        if (!$this->relationLoaded('level')) {
            $this->load('level');
        }

        $level = $this->level;

        if (!$level) {
            return null;
        }

        // current total points of the user
        $currentPoints = $this->reward_points ?? 0;

        // Points earned within this level
        $pointsInLevel = max(0, $currentPoints - $level->from_points);

        // Total points span of this level
        $levelSpan = $level->to_points - $level->from_points;

        // Progress percentage capped between 0–100
        $progressPercent = $levelSpan > 0
            ? min(100, round(($pointsInLevel / $levelSpan) * 100, 2))
            : 100;

        // Points still needed to reach next level
        $pointsToNextLevel = max(0, $level->to_points - $currentPoints);


        return [
            'id' => $level->id,
            'level' => $level->level,
            'from_points' => $level->from_points,
            'to_points' => $level->to_points,
            'points_in_level'    => $pointsInLevel,
            'points_to_next_level' => $pointsToNextLevel,
            'progress_percent'   => $progressPercent,
        ];
    }

    /**
     * Get the teams that this user manages
     */
    public function managedTeams()
    {
        return $this->belongsToMany(Team::class, 'team_managers')
            ->withTimestamps()
            ->withPivot('is_admin_approved')
            ->using(TeamManager::class);
    }

    /**
     * Get the teams that this user is a member of
     */
    public function teamMemberships()
    {
        return $this->hasMany(TeamMember::class, 'user_id');
    }

    /**
     * Get the teams that this user follows
     */
    public function followedTeams()
    {
        return $this->belongsToMany(Team::class, 'team_follows', 'user_id', 'team_id')
            ->withTimestamps();
    }

    /**
     * Get the tournaments that this user follows
     */
    public function followedTournaments()
    {
        return $this->belongsToMany(Tournament::class, 'tournament_follows', 'user_id', 'tournament_id')
            ->withTimestamps();
    }

    /**
     * Get the streams that this user has created
     */
    public function streams()
    {
        return $this->hasMany(Stream::class, 'user_id');
    }

    /**
     * Get the comments made by the user
     */
    public function comments()
    {
        return $this->hasMany(Comment::class, 'user_id');
    }

    /**
     * Get the disputes reported by this user
     */
    public function reportedDisputes()
    {
        return $this->hasMany(TeamDispute::class, 'reported_by');
    }

    /**
     * Get the forum topics created by the user
     */
    public function forumTopics()
    {
        return $this->hasMany(ForumTopic::class);
    }

    /**
     * Get the forum comments made by the user
     */
    public function forumComments()
    {
        return $this->hasMany(ForumComment::class);
    }

    /**
     * Get the forum votes made by the user
     */
    public function forumVotes()
    {
        return $this->hasMany(ForumVote::class);
    }

    /**
     * Get the badges assigned to the user
     */
    public function badges()
    {
        return $this->belongsToMany(Badge::class, 'user_badges')
            ->withPivot('assigned_by', 'assigned_at');
    }

    public function leagueGroups()
    {
        return $this->hasMany(LeagueGroupUser::class);
    }

    public function leagueHistories()
    {
        return $this->hasMany(UserLeagueHistory::class);
    }

    public function league()
    {
        return $this->belongsTo(League::class, 'league_id');
    }

    public function rewardPoints()
    {
        return $this->hasMany(RewardPointsHistory::class);
    }

    /**
     * Referral codes owned by this user (shared by them).
     */
    public function referralCodes()
    {
        return $this->hasMany(ReferralCode::class, 'owner_user_id');
    }

    /**
     * Referrals where this user is the referrer (code owner).
     */
    public function referralsGiven()
    {
        return $this->hasMany(Referral::class, 'referrer_user_id');
    }

    /**
     * Referrals where this user was referred (joined via code).
     */
    public function referralsReceived()
    {
        return $this->hasMany(Referral::class, 'referred_user_id');
    }

    /**
     * Author requests made by this user
     */
    public function authorRequests()
    {
        return $this->hasMany(AuthorRequest::class);
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * Helper to check if user has a specific role
     */
    public function hasRole(string $roleName): bool
    {
        $this->loadMissing('roles');
        return $this->roles->contains('name', $roleName);
    }

    /**
     * Check if user has ANY of the given roles.
     *
     * @param array $roles  e.g. [Role::USER, Role::AUTHOR]
     */
    public function hasAnyRole(array $roles): bool
    {
        $this->loadMissing('roles');

        return $this->roles->whereIn('name', $roles)->isNotEmpty();
    }


    // ── 2. Role helper methods ────────────────────────────────────────────────────

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(RoleConstant::SUPER_ADMIN);
    }

    public function isPodcastCreator(): bool
    {
        return $this->hasRole(RoleConstant::PODCAST_CREATOR);
    }

    public function isCreator(): bool
    {
        return $this->hasRole(RoleConstant::CREATOR);
    }

    /**
     * Assign the Podcast Creator role via the role_user pivot.
     * Mirrors the pattern in your booted() hook.
     */
    public function assignPodcastCreatorRole(): void
    {
        $role = Role::where('name', RoleConstant::PODCAST_CREATOR)->firstOrFail();
        $this->roles()->syncWithoutDetaching([$role->id]);
    }

    /**
     * Remove the Podcast Creator role from this user.
     */
    public function revokePodcastCreatorRole(): void
    {
        $role = Role::where('name', RoleConstant::PODCAST_CREATOR)->first();
        if ($role) {
            $this->roles()->detach($role->id);
        }
    }
 
 
// ── 3. Podcast relationships ──────────────────────────────────────────────────

    /**
     * Podcasts submitted by this user.
     */
    public function podcasts(): HasMany
    {
        return $this->hasMany(Podcast::class, 'created_by');
    }

    /**
     * Podcasts this user has liked.
     */
    public function podcastLikes(): HasMany
    {
        return $this->hasMany(PodcastLike::class, 'user_id');
    }

    /**
     * Podcast comments made by this user.
     */
    public function podcastComments(): HasMany
    {
        return $this->hasMany(PodcastComment::class, 'user_id');
    }

    /**
     * Podcast comment likes made by this user.
     */
    public function podcastCommentLikes(): HasMany
    {
        return $this->hasMany(PodcastCommentLike::class, 'user_id');
    }

    /**
     * Approval log entries where this user was the reviewer (Super Admin actions).
     */
    public function podcastApprovalLogs(): HasMany
    {
        return $this->hasMany(PodcastApprovalLog::class, 'reviewed_by');
    }
}
