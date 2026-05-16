<?php

namespace App\Imports;

use App\Models\Tournament;
use App\Models\Game;
use App\Models\TournamentStatus;
use Carbon\Carbon;

class TournamentsImport extends BaseImport
{
    public function getExpectedHeaders(): array
    {
        return [
            'name',
            'alias',
            'tagline',
            'description',
            'game_id',
            'tournament_status_id',
            'start_date',
            'end_date',
            'registration_start_date',
            'registration_end_date',
            'max_teams',
            'entry_fee',
            'prize_pool',
            'rules',
        ];
    }

    public function getValidationRules(): array
    {
        return [
            'name' => 'required|string|max:255|unique:tournaments,name',
            'alias' => 'required|string|max:255',
            'game_id' => 'required|uuid|exists:games,id',
            'tournament_status_id' => 'required|uuid|exists:tournament_statuses,id',
            'start_date' => 'required|date|after:today',
            'end_date' => 'required|date|after:start_date',
            'registration_start_date' => 'required|date|before:start_date',
            'registration_end_date' => 'required|date|after:registration_start_date|before:start_date',
            'max_teams' => 'required|integer|min:2|max:1000',
            'entry_fee' => 'nullable|numeric|min:0',
            'prize_pool' => 'nullable|numeric|min:0',
            'tagline' => 'nullable|string|max:500',
            'description' => 'nullable|string',
            'rules' => 'nullable|string',
        ];
    }

    public function processRow(array $row, int $rowNumber): array
    {
        // Additional business logic validation
        $this->validateBusinessRules($row);

        $tournament = Tournament::create([
            'name' => $row['name'],
            'alias' => $row['alias'],
            'tagline' => $row['tagline'] ?? null,
            'description' => $row['description'] ?? null,
            'game_id' => $row['game_id'],
            'tournament_status_id' => $row['tournament_status_id'],
            'start_date' => Carbon::parse($row['start_date']),
            'end_date' => Carbon::parse($row['end_date']),
            'registration_start_date' => Carbon::parse($row['registration_start_date']),
            'registration_end_date' => Carbon::parse($row['registration_end_date']),
            'max_teams' => $row['max_teams'],
            'entry_fee' => $row['entry_fee'] ?? 0,
            'prize_pool' => $row['prize_pool'] ?? 0,
            'rules' => $row['rules'] ?? null,
        ]);

        // You can add related models here (categories, formats, etc.)
        // $this->attachRelatedModels($tournament, $row);

        return [
            'id' => $tournament->id,
            'name' => $tournament->name,
            'alias' => $tournament->alias,
            'created_at' => $tournament->created_at,
        ];
    }

    public function getModelClass(): string
    {
        return Tournament::class;
    }

    protected function validateBusinessRules(array $row): void
    {
        // Example: Check if game exists and is active
        $game = Game::find($row['game_id']);
        if (!$game || !$game->is_active) {
            throw new \Exception("Game is not available for tournaments");
        }

        // Example: Check tournament status validity
        $status = TournamentStatus::find($row['tournament_status_id']);
        if (!$status) {
            throw new \Exception("Invalid tournament status");
        }
    }

    protected function getCustomValidationMessages(): array
    {
        return [
            'name.unique' => 'A tournament with this name already exists',
            'game_id.exists' => 'The selected game does not exist',
            'tournament_status_id.exists' => 'The selected tournament status does not exist',
        ];
    }
}
