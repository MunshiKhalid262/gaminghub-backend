<?php

// config/recommendations.php

return [
    /**
     * Configurable weights for different recommendation criteria.
     * These values are multiplied by the match counts to calculate the final relevance score.
     */
    'weights' => [
        // Weight for direct tag matches (highest priority).
        'tag' => env('RECOMMENDATION_TAG_WEIGHT', 100),
        // Weight for keyword matches in related models (e.g., genres, categories).
        'relation' => env('RECOMMENDATION_RELATION_WEIGHT', 25),
        // Weight for keyword matches in the model's own text fields.
        'text' => env('RECOMMENDATION_TEXT_WEIGHT', 10),
        // Weight for the popularity metric (e.g., downloads, views) used as a tie-breaker.
        'popularity' => env('RECOMMENDATION_POPULARITY_WEIGHT', 1),
    ],

    /**
     * Determines if the tag names themselves are translatable.
     * If true, the system will join the translations table when searching for tags.
     * If false (default), it assumes tags are universal and searches the `tags.name` column directly.
     */
    'tags_are_translatable' => env('TAGS_ARE_TRANSLATABLE', false),

    /**
     * Module definitions.
     * Each key represents a module (e.g., 'games'). The system uses this configuration
     * to dynamically build recommendation queries for any defined module.
     */
    'modules' => [
        'games' => [
            'model' => \App\Models\Game::class,
            // The relationship name on the model that links to the Tag model.
            'tag_relation' => 'tags',
            // Relational fields to search for keyword matches.
            // Format: 'relation_name' => 'field_on_related_table'
            'relations' => [
                'genres' => 'name',
                'networks' => 'name',
            ],
            // Direct text fields on the model's table to search.
            'text_fields' => ['title', 'description', 'tagline'],
            // The field used for the popularity tie-breaker. Must be a numeric column.
            'popularity_fields' => ['list_view', 'detail_view', 'download', 'like'],
        ],
        'tournaments' => [
            'model' => \App\Models\Tournament::class,
            'tag_relation' => 'tags',
            'relations' => [
                'game' => 'title',
                'registrationSteps' => 'step_text',
                'tournament_status' => 'display_name',
                'categories' => 'display_name',
                'rules' => 'rule_text',
                'faqs' => 'question',
                'formats' => 'format_text'
            ],
            'text_fields' => ['name', 'tagline'],
            'popularity_fields' => ['list_view', 'detail_view', 'like']
        ],
        'content_items' => [
            'model' => \App\Models\ContentItem::class,
            // The relationship name on the model that links to the Tag model.
            'tag_relation' => 'tags',
            // Format: 'relation_name' => 'field_on_related_table'
            'relations' => [],
            // Direct text fields on the model's table to search.
            'text_fields' => ['description'],
            // The field used for the popularity tie-breaker. Must be a numeric column.
            'popularity_fields' => ['list_view', 'detail_view', 'like', 'comment']
        ],
        'blogs' => [
            'model' => \App\Models\Blog::class,
            'tag_relation' => 'tags',
            'relations' => [],
            'text_fields' => ['title', 'summary', 'content'],
            'popularity_fields' => []
        ],
        // Add future modules like 'news' or 'social' here following the same structure.
    ],
];
