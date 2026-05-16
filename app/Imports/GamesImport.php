<?php

namespace App\Imports;

use App\Models\Game;
use App\Models\Genre;
use App\Models\Network;
use App\Models\Platform;
use App\Models\Status;
use Illuminate\Support\Str;
use Carbon\Carbon;

class GamesImport extends BaseImport
{
    public function getExpectedHeaders(): array
    {
        return [
            'title',
            'slug',
            'description',
            'short_description',
            'status_id',
            'genre_ids', // comma-separated
            'network_ids', // comma-separated
            'platform_ids', // comma-separated
            'developer',
            'publisher',
            'release_date',
            'website_url',
            'support_url',
            'min_players',
            'max_players',
            'average_playtime',
            'age_rating',
            'is_featured',
            'is_active',
            'meta_title',
            'meta_description',
            'meta_keywords',
        ];
    }

    public function getValidationRules(): array
    {
        return [
            'title' => 'required|string|max:255|unique:games,title',
            'slug' => 'required|string|max:255|unique:games,slug',
            'description' => 'nullable|string',
            'short_description' => 'nullable|string|max:500',
            'status_id' => 'required|uuid|exists:statuses,id',
            'genre_ids' => 'nullable|string',
            'network_ids' => 'nullable|string',
            'platform_ids' => 'nullable|string',
            'developer' => 'nullable|string|max:255',
            'publisher' => 'nullable|string|max:255',
            'release_date' => 'nullable|date',
            'website_url' => 'nullable|url|max:500',
            'support_url' => 'nullable|url|max:500',
            'min_players' => 'nullable|integer|min:1',
            'max_players' => 'nullable|integer|min:1|gte:min_players',
            'average_playtime' => 'nullable|integer|min:1',
            'age_rating' => 'nullable|string|max:50',
            'is_featured' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:500',
            'meta_keywords' => 'nullable|string|max:500',
        ];
    }

    public function processRow(array $row, int $rowNumber): array
    {
        // Additional business logic validation
        $this->validateBusinessRules($row);

        // Create the game
        $game = Game::create([
            'title' => $row['title'],
            'slug' => $row['slug'] ?? Str::slug($row['title']),
            'description' => $row['description'] ?? null,
            'short_description' => $row['short_description'] ?? null,
            'status_id' => $row['status_id'],
            'developer' => $row['developer'] ?? null,
            'publisher' => $row['publisher'] ?? null,
            'release_date' => isset($row['release_date']) ? Carbon::parse($row['release_date']) : null,
            'website_url' => $row['website_url'] ?? null,
            'support_url' => $row['support_url'] ?? null,
            'min_players' => $row['min_players'] ?? 1,
            'max_players' => $row['max_players'] ?? 1,
            'average_playtime' => $row['average_playtime'] ?? null,
            'age_rating' => $row['age_rating'] ?? null,
            'is_featured' => $this->toBoolean($row['is_featured'] ?? false),
            'is_active' => $this->toBoolean($row['is_active'] ?? true),
            'meta_title' => $row['meta_title'] ?? null,
            'meta_description' => $row['meta_description'] ?? null,
            'meta_keywords' => $row['meta_keywords'] ?? null,
        ]);

        // Attach related models
        $this->attachRelatedModels($game, $row);

        return [
            'id' => $game->id,
            'title' => $game->title,
            'slug' => $game->slug,
            'status_id' => $game->status_id,
            'created_at' => $game->created_at,
        ];
    }

    public function getModelClass(): string
    {
        return Game::class;
    }

    protected function validateBusinessRules(array $row): void
    {
        // Validate status exists and is active
        $status = Status::find($row['status_id']);
        if (!$status) {
            throw new \Exception("Status with ID {$row['status_id']} does not exist");
        }

        // Validate max_players >= min_players
        if (isset($row['min_players']) && isset($row['max_players'])) {
            if ($row['max_players'] < $row['min_players']) {
                throw new \Exception("Max players cannot be less than min players");
            }
        }

        // Validate release date is not in the future (if provided)
        if (isset($row['release_date'])) {
            $releaseDate = Carbon::parse($row['release_date']);
            if ($releaseDate->isFuture()) {
                throw new \Exception("Release date cannot be in the future");
            }
        }
    }

    protected function attachRelatedModels(Game $game, array $row): void
    {
        // Attach genres
        if (!empty($row['genre_ids'])) {
            $genreIds = $this->parseCommaSeparatedValues($row['genre_ids']);
            $validGenreIds = $this->getValidRelatedIds($genreIds, Genre::class, 'genre');
            $game->genres()->sync($validGenreIds);
        }

        // Attach networks
        if (!empty($row['network_ids'])) {
            $networkIds = $this->parseCommaSeparatedValues($row['network_ids']);
            $validNetworkIds = $this->getValidRelatedIds($networkIds, Network::class, 'network');
            $game->networks()->sync($validNetworkIds);
        }

        // Attach platforms
        if (!empty($row['platform_ids'])) {
            $platformIds = $this->parseCommaSeparatedValues($row['platform_ids']);
            $validPlatformIds = $this->getValidRelatedIds($platformIds, Platform::class, 'platform');
            $game->platforms()->sync($validPlatformIds);
        }
    }

    protected function parseCommaSeparatedIds(string $idsString): array
    {
        return array_filter(array_map('trim', explode(',', $idsString)));
    }

    protected function getCustomValidationMessages(): array
    {
        return [
            'title.unique' => 'A game with this title already exists',
            'slug.unique' => 'A game with this slug already exists',
            'status_id.exists' => 'The selected status does not exist',
            'max_players.gte' => 'Max players must be greater than or equal to min players',
        ];
    }
}
