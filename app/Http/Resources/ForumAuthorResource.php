<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Storage\S3StorageService;

class ForumAuthorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var S3StorageService $storage */
        $storage = app(S3StorageService::class);

        return [
            'id'     => $this->id,
            'name'   => $this->name,
            'email'  => $this->email,
            'avatar' => $this->avatar
                ? $storage->presignedDownloadUrl(
                    $this->avatar,
                    config('app.aws_temp_url_expires')
                )
                : null,
            'badges' => BadgeResource::collection(
                $this->whenLoaded('badges')
            ),
        ];
    }
}
