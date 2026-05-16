<?php

return [

    'config_types' => [

        'link_account' => [
            'required_fields' => [],
            'description' => 'User links their social account (Twitter/Discord).',
            'oauth_required' => true,
            'completion_mode' => 'instant',
        ],

        'follow_account' => [
            'required_fields' => ['url'],
            'description' => 'User must follow a specific account (e.g., Twitter handle).',
            'oauth_required' => true,
            'completion_mode' => 'instant',
        ],

        'like_post' => [
            'required_fields' => ['url'],
            'description' => 'User must like a specific post or tweet.',
            'oauth_required' => true,
            'completion_mode' => 'instant',
        ],

        'share_post' => [
            'required_fields' => ['url'],
            'description' => 'User must share or retweet a specific post.',
            'oauth_required' => true,
        ],

        'hashtag_post' => [
            'required_fields' => ['hashtag'],
            'description' => 'User must post using a specific hashtag.',
            'oauth_required' => true,
        ],

        'event_participation' => [
            'required_fields' => ['url'],
            'description' => 'User participates in an event (manual proof required).',
            'oauth_required' => false,
            'completion_mode' => 'instant',
        ],

        'subscribe_channel' => [
            'required_fields' => ['url'],
            'description' => 'User must subscribe or join a channel.',
            'oauth_required' => false,
            'completion_mode' => 'progress',
        ],
        'login_streak' => [
            'required_fields' => [],
            'description' => 'User must log in daily to maintain a streak.',
            'oauth_required' => false,
            'completion_mode' => 'progress',
        ],
        'followers_count' => [
            'required_fields' => ['min_followers'],
            'description' => 'User must achieve a minimum number of followers.',
            'oauth_required' => false,
            'completion_mode' => 'progress',
        ],
        'following_count' => [
            'required_fields' => ['min_following'],
            'description' => 'User must achieve a minimum number of followings.',
            'oauth_required' => false,
            'completion_mode' => 'progress',
        ],
        'first_post' => [
            'required_fields' => [],
            'description' => 'User must make their first post on the platform.',
            'oauth_required' => false,
            'completion_mode' => 'instant',
        ],
        'first_stream' => [
            'required_fields' => [],
            'description' => 'User must start their first live stream.',
            'oauth_required' => false,
            'completion_mode' => 'instant',
        ],
        'first_comment' => [
            'required_fields' => [],
            'description' => 'User must make their first comment.',
            'oauth_required' => false,
            'completion_mode' => 'instant',
        ],
        'game_review' => [
            'required_fields' => ['min_rating', 'target_count'],
            'description' => 'User must review/rate a game.',
            'oauth_required' => false,
            'completion_mode' => 'instant',
        ],
    ]

];
