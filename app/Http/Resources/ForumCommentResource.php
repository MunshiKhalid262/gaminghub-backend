<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumCommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $userVote = null;
        $user = auth('sanctum')->user();
        if ($user && $this->relationLoaded('votes')) {
            $vote = $this->votes
                ->firstWhere('user_id', $user->id);

            $userVote = $vote?->vote;
        }

        return [
            'id'         => $this->id,
            'body'       => $this->body,
            'created_at' => $this->created_at,

            // Vote counts (from columns)
            'upvote_count'   => $this->upvote_count,
            'downvote_count' => $this->downvote_count,

            // Logged-in user vote (null for guest)
            'user_vote' => $userVote, // up | down | null

            // Slim author with avatar
            'author' => new ForumAuthorResource(
                $this->whenLoaded('author')
            ),
            // nested replies
            'replies' => ForumCommentResource::collection($this->whenLoaded('replies')),
        ];
    }
}
