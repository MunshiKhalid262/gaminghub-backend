<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ForumFlagResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            // Flag info
            'flagged_type' => $this->flagged_type,
            'flagged_id' => $this->flagged_id,
            'reason' => $this->reason,
            'confidence_score' => $this->confidence_score,
            'created_at' => $this->created_at,

            // Who flagged
            'flagged_by' => [
                'id' => $this->user?->id,
                'name' => $this->user?->name,
                'email' => $this->user?->email,
            ],

            // Flagged entity
            'entity' => $this->whenLoaded('flagged', function () {
                return match ($this->flagged_type) {
                    'topic' => [
                        'id' => $this->flagged->id,
                        'title' => $this->flagged->title,
                        'slug' => $this->flagged->slug,
                        'author' => [
                            'id' => $this->flagged->author?->id,
                            'name' => $this->flagged->author?->name,
                        ],
                    ],
                    'comment' => [
                        'id' => $this->flagged->id,
                        'body' => $this->flagged->body,
                        'topic' => [
                            'id' => $this->flagged->topic?->id,
                            'title' => $this->flagged->topic?->title,
                        ],
                        'author' => [
                            'id' => $this->flagged->author?->id,
                            'name' => $this->flagged->author?->name,
                        ],
                    ],
                };
            }),
        ];
    }
}
