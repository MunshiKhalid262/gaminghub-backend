<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\Translatable;

class Team extends Model
{
    use HasUuid, SoftDeletes, HasFactory, Translatable;

    protected $fillable = [
        'id',
        'team_name',
        'slug',
        'icon',
        'team_description',
        'primary_game_id',
        'region',
        'team_size',
        'team_is_private',
        'is_team_verified_by_admin',
        'is_active',
        'additional_requirements',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    // protected $translatable = [
    //     'team_name',
    //     'team_description',
    //     'additional_requirements',
    // ];

    protected $casts = [
        'team_is_private' => 'boolean',
        'is_team_verified_by_admin' => 'boolean',
        'is_active' => 'boolean',
        'team_size' => 'integer',
    ];

    /**
     * Get the primary game for this team
     */
    public function primaryGame()
    {
        return $this->belongsTo(Game::class, 'primary_game_id');
    }

    /**
     * Get the skill levels for this team
     */
    public function skillLevels()
    {
        return $this->belongsToMany(SkillLevel::class, 'team_skill_levels')
            ->withTimestamps()
            ->using(TeamSkillLevel::class);
    }

    /**
     * Get the play styles for this team
     */
    public function playStyles()
    {
        return $this->belongsToMany(PlayStyle::class, 'team_play_styles')
            ->withTimestamps()
            ->using(TeamPlayStyle::class);
    }

    /**
     * Get the managers (users) for this team
     */
    public function managers()
    {
        return $this->belongsToMany(User::class, 'team_managers')
            ->withTimestamps()
            ->withPivot('is_admin_approved')
            ->using(TeamManager::class);
    }

    /**
     * Get the members (users) for this team
     */
    public function members()
    {
        return $this->hasMany(TeamMember::class, 'team_id');
    }

    /**
     * Get the users that follow this team
     */
    public function followers()
    {
        return $this->belongsToMany(User::class, 'team_follows', 'team_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * Get the disputes for this team
     */
    public function disputes()
    {
        return $this->hasMany(TeamDispute::class, 'team_id');
    }

    /**
     * Get the tournaments won by this team
     */
    public function tournamentsWon()
    {
        return $this->hasMany(TeamTournamentOwn::class, 'team_id');
    }

    /**
     * Get the trophies won by this team
     */
    public function trophiesWon()
    {
        return $this->hasMany(TeamTrophyOwn::class, 'team_id');
    }

    /**
     * Get the announcements for this team
     */
    public function announcements()
    {
        return $this->hasMany(TeamAnnouncement::class, 'team_id');
    }

    /**
     * Get the tournament registrations for this team
     */
    public function tournamentRegistrations()
    {
        return $this->hasMany(TeamsTournamentRegistration::class, 'team_id');
    }
}
