<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserRewarded
{
    use Dispatchable, SerializesModels;

    public string $userId;
    public string $rewardPointId;
    public int $points;
    public ?string $source;

    public function __construct(
        string $userId,
        string $rewardPointId,
        int $points,
        ?string $source = null
    ) {
        $this->userId        = $userId;
        $this->rewardPointId = $rewardPointId;
        $this->points        = $points;
        $this->source        = $source;
    }
}
