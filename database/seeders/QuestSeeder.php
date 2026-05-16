<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use App\Models\Quest;
use App\Models\QuestSubtask;
use Illuminate\Validation\ValidationException;

class QuestSeeder extends Seeder
{
    public function run()
    {
        $configRules = config('quest_config');

        // --- SIMPLE QUESTS ---
        $simpleQuests = [
            [
                'title' => 'Follow us on Twitter',
                'description' => 'Follow our official Twitter handle to stay updated.',
                'type' => 'simple',
                'points' => 50,
                'button_text' => 'Follow Now',
                'platform' => 'Twitter',
                'action_type' => 'oauth',
                'category' => 'Social Media',
                'streak_enabled' => false,
                'required_days' => null,
                'bonus_points' => null,
                'config' => [
                    'client_id' => 'TWITTER_CLIENT_ID',
                    'client_secret' => 'TWITTER_CLIENT_SECRET',
                    'callback_url' => 'https://yourapp.com/auth/twitter/callback',
                ],
            ],
            [
                'title' => 'Daily Login Streak',
                'description' => 'Log in for 7 consecutive days to earn bonus points.',
                'type' => 'simple',
                'points' => 100,
                'button_text' => 'Check-in',
                'platform' => 'System',
                'action_type' => 'daily_login',
                'category' => 'Daily Challenge',
                'streak_enabled' => true,
                'required_days' => 7,
                'bonus_points' => 500,
                'config' => [
                    'type' => 'streak',
                ],
            ],
            [
                'title' => 'Join Our Discord Server',
                'description' => 'Become part of our growing Discord community.',
                'type' => 'simple',
                'points' => 40,
                'button_text' => 'Join Now',
                'platform' => 'Discord',
                'action_type' => 'oauth',
                'category' => 'Community',
                'streak_enabled' => false,
                'required_days' => null,
                'bonus_points' => null,
                'config' => [
                    'invite_link' => 'https://discord.gg/ourcommunity',
                    'role_required' => 'member',
                ],
            ],
        ];

        foreach ($simpleQuests as $questData) {
            $this->validateConfig($configRules, $questData['action_type'], $questData['platform'], $questData['config']);

            Quest::create([
                'title' => $questData['title'],
                'slug' => Str::slug($questData['title']),
                'description' => $questData['description'],
                'type' => $questData['type'],
                'points' => $questData['points'],
                'button_text' => $questData['button_text'],
                'platform' => $questData['platform'],
                'action_type' => $questData['action_type'],
                'category' => $questData['category'],
                'config' => $questData['config'],
                'is_active' => true,
                'status' => 'published',
            ]);
        }

        // --- QUEST WITH SUBTASKS ---
        $mainQuest = Quest::create([
            'title' => 'Social Media Engagement Master',
            'slug' => Str::slug('Social Media Engagement Master'),
            'description' => 'Complete all social media-related actions to become an engagement master.',
            'type' => 'subtask',
            'points' => 0,
            'button_text' => 'Start Journey',
            'platform' => null,
            'action_type' => null,
            'category' => 'Engagement',
            'streak_enabled' => false,
            'required_days' => null,
            'bonus_points' => null,
            'is_active' => true,
            'status' => 'published',
            'config' => [
                'type' => 'multi_platform',
            ],
        ]);

        $subtasks = [
            [
                'title' => 'Follow us on Instagram',
                'description' => 'Follow our Instagram page.',
                'points' => 40,
                'button_text' => 'Follow',
                'platform' => 'Instagram',
                'action_type' => 'oauth',
                'config' => [
                    'client_id' => 'INSTAGRAM_CLIENT_ID',
                    'client_secret' => 'INSTAGRAM_CLIENT_SECRET',
                    'callback_url' => 'https://yourapp.com/auth/instagram/callback',
                ],
            ],
            [
                'title' => 'Share a post on Twitter',
                'description' => 'Share our latest post on Twitter.',
                'points' => 60,
                'button_text' => 'Share Now',
                'platform' => 'Twitter',
                'action_type' => 'share_post',
                'config' => [
                    'post_link' => 'https://twitter.com/ourpost'
                ],
            ],
        ];

        foreach ($subtasks as $subtask) {
            $this->validateConfig($configRules, $subtask['action_type'], $subtask['platform'], $subtask['config']);

            QuestSubtask::create([
                'quest_id' => $mainQuest->id,
                'title' => $subtask['title'],
                'description' => $subtask['description'],
                'points' => $subtask['points'],
                'button_text' => $subtask['button_text'],
                'platform' => $subtask['platform'],
                'action_type' => $subtask['action_type'],
                'config' => $subtask['config'],
            ]);
        }
    }

    /**
     * Validate config fields against quest_config.php rules
     */
    private function validateConfig($rules, $actionType, $platform, $config)
    {
        if (!isset($rules[$actionType][$platform])) {
            echo "⚠️  Warning: No config rule found for {$platform} ({$actionType}). Skipping validation.\n";
            return;
        }

        $required = $rules[$actionType][$platform]['required'] ?? [];
        $missing = [];

        foreach ($required as $field) {
            if (!array_key_exists($field, $config)) {
                $missing[] = $field;
            }
        }

        if (!empty($missing)) {
            throw ValidationException::withMessages([
                'config' => "Missing required config fields for {$platform} ({$actionType}): " . implode(', ', $missing),
            ]);
        }
    }
}
