<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumTopicShowResource extends JsonResource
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
            'id'            => $this->id,
            'locale'        => $this->locale,
            'title'         => $this->title,
            'slug'          => $this->slug,
            'body'          => $this->body,
            'status'        => $this->status,

            // ✅ Vote info
            'upvote_count'   => $this->upvote_count,
            'downvote_count' => $this->downvote_count,
            'user_vote'      => $userVote,

            'comment_count' => $this->comment_count,
            'created_at'    => $this->created_at,

            'author' => new ForumAuthorResource(
                $this->whenLoaded('author')
            ),

            'comments' => ForumCommentResource::collection(
                $this->whenLoaded('comments')
            ),

            'images' => ForumTopicImageResource::collection(
                $this->whenLoaded('images')
            ),
        ];
    }
}
