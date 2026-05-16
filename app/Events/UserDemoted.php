<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class UserDemoted implements ShouldBroadcastNow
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
            'en' => "You have been demoted from {$fromLeagueName} to {$toLeagueName}. Keep pushing to climb back!",
            'es' => "Has sido descendido de {$fromLeagueName} a {$toLeagueName}. ¡Sigue esforzándote!",
            'it' => "Sei stato retrocesso da {$fromLeagueName} a {$toLeagueName}. Continua a impegnarti!",
            'ro' => "Ai fost retrogradat din {$fromLeagueName} în {$toLeagueName}. Continuă să lupți!",
        ];

        $this->data = [
            'type'            => 'league_demotion',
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
        return 'user.league.demoted';
    }
}
