<?php

namespace App\Services\Quest;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class QuestVerificationResolver
{
    public function resolve(?string $module, string $type): QuestVerifierInterface
    {
        //
        $module = $module ?? 'creator';

        $map = [

            // 🔹 CREATOR
            'creator' => [
                'first_post' => \App\Services\Quest\Verifiers\Creator\CreatorFirstPostVerifier::class,
                'first_comment' => \App\Services\Quest\Verifiers\Creator\CreatorFirstCommentVerifier::class,
                'first_stream' => \App\Services\Quest\Verifiers\Creator\CreatorFirstStreamVerifier::class,
                'followers_count' => \App\Services\Quest\Verifiers\Creator\CreatorFollowersVerifier::class,
                'following_count' => \App\Services\Quest\Verifiers\Creator\CreatorFollowingVerifier::class,
            ],

            // 🔹 COMMUNITY
            'community' => [
                'first_post' => \App\Services\Quest\Verifiers\Community\CommunityFirstPostVerifier::class,
                'first_comment' => \App\Services\Quest\Verifiers\Community\CommunityFirstCommentVerifier::class,
            ],

            // 🔹 PODCAST
            'podcasts' => [
                'first_post' => \App\Services\Quest\Verifiers\Podcast\PodcastFirstPostVerifier::class,
            ],

            // 🔹 AUTHOR
            'author' => [
                'first_post' => \App\Services\Quest\Verifiers\Author\AuthorFirstPostVerifier::class,
            ],
        ];

        if (!isset($map[$module][$type])) {
            throw new \Exception("No verifier found for module [$module] and type [$type]");
        }

        return app($map[$module][$type]);
    }
}
