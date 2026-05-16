<?php

namespace App\Listeners;

use App\Events\TopicApproved;
use App\Events\CommentCreated;
use App\Events\VoteReceived;
use App\Services\BadgeRuleService;

class AssignAutoBadgeListener
{
    protected BadgeRuleService $badgeRuleService;

    public function __construct(BadgeRuleService $badgeRuleService)
    {
        $this->badgeRuleService = $badgeRuleService;
    }

    public function handle(object $event): void
    {
        if ($event instanceof TopicApproved) {
            $this->badgeRuleService->evaluate('topic_approved', $event->userId);
        }

        if ($event instanceof CommentCreated) {
            $this->badgeRuleService->evaluate('comment_created', $event->userId);
        }

        if ($event instanceof VoteReceived) {
            $this->badgeRuleService->evaluate('vote_received', $event->userId);
        }
    }
}
