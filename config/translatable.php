<?php
return [
    // List models you want to handle with the sync command / admin API.
    // For each model provide the keys that should be translated.
    'models' => [
        \App\Models\Tournament::class => [
            'fields' => ['name', 'alias', 'thumbnail', 'prize', 'prize_summary', 'description', 'format', 'organizer_name', 'organizer_description', 'tagline'],
        ],
        \App\Models\Game::class => [
            'fields' => ['title', 'tagline', 'description'],
        ],
        \App\Models\TournamentImage::class => [
            'fields' => ['image_path'],
        ],
        \App\Models\EmailTemplate::class => [
            'fields' => ['name', 'subject', 'body'],
        ],
        \App\Models\GameFeature::class => [
            'fields' => ['title', 'description'],
        ],
        \App\Models\GameImage::class => [
            'fields' => ['image_path'],
        ],
        \App\Models\GameSocial::class => [
            'fields' => ['name'],
        ],
        \App\Models\Genre::class => [
            'fields' => ['name'],
        ],
        \App\Models\Level::class => [
            'fields' => ['name'],
        ],
        \App\Models\Network::class => [
            'fields' => ['name'],
        ],
        \App\Models\Platform::class => [
            'fields' => ['name'],
        ],
        \App\Models\Status::class => [
            'fields' => ['name'],
        ],
        \App\Models\TournamentBracketType::class => [
            'fields' => ['name', 'display_name', 'description'],
        ],
        \App\Models\TournamentFaq::class => [
            'fields' => ['question', 'answer'],
        ],
        \App\Models\TournamentFormat::class => [
            'fields' => ['format_text'],
        ],
        \App\Models\TournamentRule::class => [
            'fields' => ['rule_text'],
        ],
        \App\Models\TournamentRegistrationStep::class => [
            'fields' => ['step_text'],
        ],
        \App\Models\TournamentStatus::class => [
            'fields' => ['name', 'display_name', 'description'],
        ],
        \App\Models\User::class => [
            'fields' => ['name'],
        ],
        \App\Models\Quest::class => [
            'fields' => ['title', 'description'],
        ],
        \App\Models\Ad::class => [
            'fields' => ['title', 'description', 'media_url', 'cta_label'],
        ],
        \App\Models\Blog::class => [
            'fields' => ['title', 'summary', 'content'],
        ],
        \App\Models\League::class => [
            'fields' => ['name'],
        ],
        \App\Models\FeaturedCategory::class => [
            'fields' => ['name'],
        ],
        \App\Models\BlogCategory::class => [
            'fields' => ['name', 'description'],
        ],
        \App\Models\PodcastCategory::class => [
            'fields' => ['name', 'description'],
        ],
        \App\Models\AwardCategory::class => [
            'fields' => ['name'],
        ],

    ],

    // default language
    'default_locale' => 'en',

    // available locales
    'locales' => [
        "af",
        "sq",
        "am",
        "ar",
        "hy",
        "ay",
        "az",
        "be",
        "bn",
        "bi",
        "bs",
        "bg",
        "my",
        "ca",
        "ch",
        "zh",
        "hr",
        "cs",
        "da",
        "nl",
        "dz",
        "en",
        "et",
        "fi",
        "fr",
        "ka",
        "de",
        "el",
        "gn",
        "hi",
        "hu",
        "is",
        "id",
        "it",
        "ja",
        "kk",
        "km",
        "ko",
        "ky",
        "lo",
        "lv",
        "lt",
        "mk",
        "ms",
        "mn",
        "ne",
        "no",
        "nn",
        "pl",
        "pt",
        "ro",
        "ru",
        "sr",
        "si",
        "sk",
        "es",
        "sv",
        "th",
        "tr",
        "uk",
        "vi"
    ],

    // When a model is updated, should we sync the 'en' literals to keep default in sync?
    'sync_default_on_update' => true,
];
