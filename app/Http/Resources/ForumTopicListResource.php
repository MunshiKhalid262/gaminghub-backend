<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumTopicListResource extends JsonResource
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
            'user_id'       => $this->user_id,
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
            'approved_by'   => $this->approved_by,
            'approved_at'   => $this->approved_at,
            'is_hidden'     => $this->is_hidden,
            'is_flagged'     => $this->is_flagged,
            'rejection_reason' => $this->rejection_reason,
            'created_at'    => $this->created_at,

            'author' => new ForumAuthorResource(
                $this->whenLoaded('author')
            ),
            'images' => ForumTopicImageResource::collection(
                $this->whenLoaded('images')
            ),
            'flags' => ForumFlagResource::collection(
                $this->whenLoaded('flags')
            ),
            'tags' => $this->when(
                $this->relationLoaded('tags'),
                fn() => $this->tags->map(fn($t) => ['id' => $t->id, 'name' => $t->name])->values()
            ),
        ];
    }
}
