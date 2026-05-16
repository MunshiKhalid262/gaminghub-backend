<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\Mail\MailerContract;
use App\Constants\EmailTemplate as EmailTemplateConst;
use App\Models\{Team, Tournament, TeamManager, TeamMember};
use App\Helpers\IcsGenerator;
use Illuminate\Support\Facades\Log;

class SendTeamTournamentRegistrationEmails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $teamId;
    protected string $tournamentId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $teamId, string $tournamentId)
    {
        $this->teamId = $teamId;
        $this->tournamentId = $tournamentId;
    }

    /**
     * Execute the job.
     */
    public function handle(MailerContract $mailer): void
    {
        try {
            // Load team and tournament
            $team = Team::find($this->teamId);
            $tournament = Tournament::find($this->tournamentId);

            if (!$team || !$tournament) {
                Log::warning(__METHOD__ . ": Team or Tournament not found", [
                    'team_id' => $this->teamId,
                    'tournament_id' => $this->tournamentId
                ]);
                return;
            }

            // Get all team members (managers and regular members) with user info
            $teamManagers = TeamManager::with('user')
                ->where('team_id', $this->teamId)
                ->whereNull('deleted_at')
                ->get();

            $teamMembers = TeamMember::with('user')
                ->where('team_id', $this->teamId)
                ->where(function ($query) {
                    $query->where('is_admin_approved', true)
                        ->orWhere('is_manager_approved', true);
                })
                ->whereNull('deleted_at')
                ->get();

            // Collect all team users
            $allTeamUsers = collect();

            // Add managers
            foreach ($teamManagers as $manager) {
                if ($manager->user && $manager->user->email) {
                    $allTeamUsers->push($manager->user);
                }
            }

            // Add regular members
            foreach ($teamMembers as $member) {
                if ($member->user && $member->user->email) {
                    // Avoid duplicates if a user is both manager and member
                    if (!$allTeamUsers->contains('id', $member->user->id)) {
                        $allTeamUsers->push($member->user);
                    }
                }
            }

            // ICS attachment for calendar (same for all team members)
            $icsContent = IcsGenerator::forTournament($tournament);
            $attachments = [
                [
                    'content' => $icsContent,
                    'filename' => 'tournament.ics',
                    'mime' => 'text/calendar',
                ],
            ];

            // Send email to all team members (with ICS calendar attachment)
            foreach ($allTeamUsers as $teamUser) {
                try {
                    $mailer->send($teamUser->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $teamUser->name ?? 'User',
                        'team_name' => $team->team_name ?? 'Team',
                        'action' => 'tournament registration successful',
                        'message' => '<p>Your team <strong>' . ($team->team_name ?? 'Team') . '</strong> has successfully registered for the tournament <strong>' . ($tournament->name ?? 'Tournament') . '</strong>. Good luck!</p><p>An event has been attached to this email so you can add it to your calendar.</p>',
                    ], $attachments);
                    Log::info(__METHOD__ . ": Team tournament registration email sent to team member.", [
                        'user_id' => $teamUser->id,
                        'team_id' => $this->teamId,
                        'tournament_id' => $this->tournamentId,
                        'email' => $teamUser->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . ": Failed to send team tournament registration email.", [
                        'user_id' => $teamUser->id,
                        'team_id' => $this->teamId,
                        'tournament_id' => $this->tournamentId,
                        'email' => $teamUser->email,
                        'error' => $e->getMessage()
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Error processing team tournament registration emails job.", [
                'team_id' => $this->teamId,
                'tournament_id' => $this->tournamentId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e; // Re-throw to mark job as failed
        }
    }
}
