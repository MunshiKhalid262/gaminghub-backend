<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class UserPromoted implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(
        string $userId,
        string $fromLeagueId,
        string $toLeagueId,
        string $fromLeagueName,
        string $toLeagueName
    ) {
        $this->user_id = $userId;

        $this->message = [
            'en' => "Congratulations! You have been promoted from {$fromLeagueName} to {$toLeagueName}.",
            'es' => "¡Felicidades! Has sido ascendido de {$fromLeagueName} a {$toLeagueName}.",
            'it' => "Congratulazioni! Sei stato promosso da {$fromLeagueName} a {$toLeagueName}.",
            'ro' => "Felicitări! Ai fost promovat din {$fromLeagueName} în {$toLeagueName}.",
        ];

        $this->data = [
            'type'            => 'league_promotion',
            'from_league_id'  => $fromLeagueId,
            'to_league_id'    => $toLeagueId,
            'from_league'     => $fromLeagueName,
            'to_league'       => $toLeagueName,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.league.promoted';
    }
}
