<?php

/**
 * Sample Dataset for Team Model
 * 
 * This file contains sample data for testing and seeding Teams
 * Note: Replace UUIDs with actual IDs from your database
 */

return [
    // Team 1: Competitive Esports Team
    [
        'team_name' => 'Elite Warriors',
        'icon' => 'teams/icons/elite-warriors.png', // S3 path after upload
        'team_description' => 'A competitive esports team focused on FPS games. We participate in tournaments and ranked matches. Looking for skilled players who can commit to regular practice sessions.',
        'primary_game_id' => null, // Replace with actual Game UUID
        'region' => 'North America',
        'team_size' => 5,
        'team_is_private' => false,
        'additional_requirements' => 'Must have Discord, minimum rank: Diamond, available for practice 3x per week',
        'skill_level_ids' => [], // Replace with actual SkillLevel UUIDs
        'play_style_ids' => [], // Replace with actual PlayStyle UUIDs
    ],

    // Team 2: Casual Gaming Group
    [
        'team_name' => 'Chill Gamers',
        'icon' => 'teams/icons/chill-gamers.png',
        'team_description' => 'A friendly casual gaming community. We play for fun and enjoy various games together. No pressure, just good times!',
        'primary_game_id' => null,
        'region' => 'Europe',
        'team_size' => 10,
        'team_is_private' => false,
        'additional_requirements' => 'Be respectful and friendly. All skill levels welcome!',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 3: Private Competitive Team
    [
        'team_name' => 'Shadow Squad',
        'icon' => 'teams/icons/shadow-squad.png',
        'team_description' => 'Elite competitive team with strict requirements. We compete in major tournaments and maintain high standards.',
        'primary_game_id' => null,
        'region' => 'Asia',
        'team_size' => 6,
        'team_is_private' => true,
        'additional_requirements' => 'Invitation only. Must have tournament experience and top 100 ranking.',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 4: MMORPG Guild
    [
        'team_name' => 'Dragon Riders Guild',
        'icon' => 'teams/icons/dragon-riders.png',
        'team_description' => 'Active MMORPG guild looking for dedicated players. We do raids, dungeons, and PvP content regularly.',
        'primary_game_id' => null,
        'region' => 'Global',
        'team_size' => 50,
        'team_is_private' => false,
        'additional_requirements' => 'Level 80+, active daily, must join Discord server',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 5: Mobile Gaming Squad
    [
        'team_name' => 'Mobile Legends Squad',
        'icon' => 'teams/icons/mobile-legends.png',
        'team_description' => 'Mobile gaming team specializing in MOBA games. We play ranked matches and participate in mobile esports events.',
        'primary_game_id' => null,
        'region' => 'South America',
        'team_size' => 5,
        'team_is_private' => false,
        'additional_requirements' => 'Must have stable internet, minimum Mythic rank, available evenings',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 6: Beginner Friendly Team
    [
        'team_name' => 'Newbie Alliance',
        'icon' => 'teams/icons/newbie-alliance.png',
        'team_description' => 'Perfect for new players! We help beginners learn the game and improve together. No experience required.',
        'primary_game_id' => null,
        'region' => 'North America',
        'team_size' => 20,
        'team_is_private' => false,
        'additional_requirements' => 'New players welcome! We provide coaching and tips.',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 7: Streaming Team
    [
        'team_name' => 'Content Creators United',
        'icon' => 'teams/icons/content-creators.png',
        'team_description' => 'Team of streamers and content creators. We collaborate on streams, create content together, and support each other\'s channels.',
        'primary_game_id' => null,
        'region' => 'Global',
        'team_size' => 15,
        'team_is_private' => false,
        'additional_requirements' => 'Must be an active streamer/content creator, minimum 100 followers',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],

    // Team 8: Tournament Focused
    [
        'team_name' => 'Champions League',
        'icon' => 'teams/icons/champions-league.png',
        'team_description' => 'Serious tournament team. We compete in weekly tournaments and aim for championships. High commitment required.',
        'primary_game_id' => null,
        'region' => 'Europe',
        'team_size' => 8,
        'team_is_private' => true,
        'additional_requirements' => 'Tournament experience required, must attend all scheduled practices, minimum rank: Master',
        'skill_level_ids' => [],
        'play_style_ids' => [],
    ],
];

/**
 * Example usage with relationships:
 * 
 * // Assuming you have SkillLevels and PlayStyles in database
 * $skillLevels = SkillLevel::pluck('id')->toArray();
 * $playStyles = PlayStyle::pluck('id')->toArray();
 * $game = Game::first(); // Get a game
 * 
 * $teamData = [
 *     'team_name' => 'Elite Warriors',
 *     'icon' => 'teams/icons/elite-warriors.png',
 *     'team_description' => 'A competitive esports team...',
 *     'primary_game_id' => $game->id,
 *     'region' => 'North America',
 *     'team_size' => 5,
 *     'team_is_private' => false,
 *     'additional_requirements' => 'Must have Discord...',
 *     'skill_level_ids' => [$skillLevels[0], $skillLevels[1]], // Intermediate, Advanced
 *     'play_style_ids' => [$playStyles[0]], // Competitive
 * ];
 * 
 * // Using TeamsService
 * $team = $teamsService->teamsCRUD('create', $teamData);
 */

/**
 * Sample Skill Levels (for reference):
 * - Beginner
 * - Intermediate
 * - Advanced
 * - Expert
 * - Professional
 * 
 * Sample Play Styles (for reference):
 * - Competitive
 * - Casual
 * - Ranked
 * - Tournament
 * - Social
 * - Streaming
 */

