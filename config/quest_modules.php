<?php
// config/quest_modules.php

return [

    /*
     * Each module defines:
     *   label        — shown in the admin dropdown
     *   redirect_path — where the frontend sends the user to complete the mission
     */

    'games' => [
        'label'         => 'Games',
        'redirect_path' => '/games',
    ],

    'tournaments' => [
        'label'         => 'Tournaments',
        'redirect_path' => '/tournaments',
    ],

    'community' => [
        'label'         => 'Community',
        'redirect_path' => '/community',
    ],

    'creator' => [
        'label'         => 'Creator',
        'redirect_path' => '/creator',
    ],

    'author' => [
        'label'         => 'Author',
        'redirect_path' => '/profile?role=Author',
    ],

    'podcasts' => [
        'label'         => 'Podcasts',
        'redirect_path' => '/podcasts',
    ],

    'profile' => [
        'label'         => 'Profile',
        'redirect_path' => '/profile',
    ],

];
