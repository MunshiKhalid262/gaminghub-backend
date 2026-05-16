<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [ 
        'key' => env('MAIL_USERNAME'),
        'secret' => env('MAIL_PASSWORD'),
        'region' => env('AWS_DEFAULT_REGION', 'us-west-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'twitter' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
        'redirect' => env('TWITTER_REDIRECT_URI'),
    ],

    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect' => env('DISCORD_REDIRECT_URI'),
    ],

    'twitch' => [
        'client_id' => env('TWITCH_CLIENT_ID'),
        'client_secret' => env('TWITCH_CLIENT_SECRET'),
        'redirect' => env('TWITCH_REDIRECT_URI'),
        'webhook_secret' => env('TWITCH_WEBHOOK_SECRET'),
    ],

    'telegram' => [
        'bots' => [
            'en' => [
                'username' => env('TELEGRAM_BOT_USERNAME_EN'),
                'token'    => env('TELEGRAM_BOT_TOKEN_EN'),
            ],
            'es' => [
                'username' => env('TELEGRAM_BOT_USERNAME_ES'),
                'token'    => env('TELEGRAM_BOT_TOKEN_ES'),
            ],
            'it' => [
                'username' => env('TELEGRAM_BOT_USERNAME_IT'),
                'token'    => env('TELEGRAM_BOT_TOKEN_IT'),
            ],
            'ro' => [
                'username' => env('TELEGRAM_BOT_USERNAME_RO'),
                'token'    => env('TELEGRAM_BOT_TOKEN_RO'),
            ],
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URL'),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
    ],


];
