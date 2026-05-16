<?php

namespace App\Services\League;

use App\Models\LeagueSeason;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeagueSeasonService
{
    /*
    |--------------------------------------------------------------------------
    | Fetch
    |--------------------------------------------------------------------------
    */

    public function list(array $filters = [])
    {
        return LeagueSeason::query()

            ->when(
                isset($filters['type']),
                fn($q) => $q->where('type', $filters['type'])
            )

            ->when(
                isset($filters['status']),
                fn($q) => $q->where('status', $filters['status'])
            )

            ->when(
                isset($filters['is_active']),
                fn($q) => $q->where(
                    'is_active',
                    filter_var(
                        $filters['is_active'],
                        FILTER_VALIDATE_BOOLEAN
                    )
                )
            )

            ->latest()
            ->paginate(20);
    }

    public function findOrFail(string $id): LeagueSeason
    {
        return LeagueSeason::findOrFail($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Create
    |--------------------------------------------------------------------------
    */

    public function create(array $data): LeagueSeason
    {
        return DB::transaction(function () use ($data) {

            $this->validateSeason($data);

            $season = LeagueSeason::create([
                'name' => $data['name'],
                'type' => $data['type'],
                'status' => $data['status'] ?? 'draft',
                'is_active' => $data['is_active'] ?? false,
                'auto_reset' => $data['auto_reset'] ?? false,

                'start_at' => Carbon::parse($data['start_at']),
                'end_at' => Carbon::parse($data['end_at']),
            ]);

            /*
            |--------------------------------------------------------------------------
            | Activate immediately if requested
            |--------------------------------------------------------------------------
            */

            if ($season->is_active) {
                $this->activate($season);
            }

            return $season->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */

    public function update(
        LeagueSeason $season,
        array $data
    ): LeagueSeason {

        return DB::transaction(function () use (
            $season,
            $data
        ) {

            /*
            |--------------------------------------------------------------------------
            | Prevent updating closed/archive seasons
            |--------------------------------------------------------------------------
            */

            if (
                in_array(
                    $season->status,
                    ['closed', 'archived']
                )
            ) {
                throw ValidationException::withMessages([
                    'season' => [
                        'Closed or archived seasons cannot be modified.'
                    ]
                ]);
            }

            $payload = [
                'name' => $data['name'] ?? $season->name,
                'type' => $data['type'] ?? $season->type,
                'start_at' => $data['start_at'] ?? $season->start_at,
                'end_at' => $data['end_at'] ?? $season->end_at,
                'auto_reset' => $data['auto_reset']
                    ?? $season->auto_reset,
            ];

            $this->validateSeason(
                $payload,
                $season->id
            );

            $season->update($payload);

            return $season->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Activate
    |--------------------------------------------------------------------------
    */

    public function activate(
        LeagueSeason $season
    ): LeagueSeason {

        return DB::transaction(function () use ($season) {

            /*
            |--------------------------------------------------------------------------
            | Cannot activate archived/closed season
            |--------------------------------------------------------------------------
            */

            if (
                in_array(
                    $season->status,
                    ['closed', 'archived']
                )
            ) {
                throw ValidationException::withMessages([
                    'season' => [
                        'Closed or archived seasons cannot be activated.'
                    ]
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Close overlapping active seasons of same type
            |--------------------------------------------------------------------------
            */

            $overlapping = LeagueSeason::query()

                ->where('id', '!=', $season->id)

                ->where('type', $season->type)

                ->where('is_active', true)

                ->where(function ($q) use ($season) {

                    $q->whereBetween(
                        'start_at',
                        [$season->start_at, $season->end_at]
                    )

                    ->orWhereBetween(
                        'end_at',
                        [$season->start_at, $season->end_at]
                    )

                    ->orWhere(function ($qq) use ($season) {

                        $qq->where(
                            'start_at',
                            '<=',
                            $season->start_at
                        )

                        ->where(
                            'end_at',
                            '>=',
                            $season->end_at
                        );
                    });
                })

                ->get();

            foreach ($overlapping as $activeSeason) {

                $activeSeason->update([
                    'is_active' => false,
                    'status' => 'closed',
                    'closed_at' => now(),
                ]);
            }

            $season->update([
                'is_active' => true,
                'status' => 'active',
                'activated_at' => now(),
            ]);

            return $season->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Deactivate
    |--------------------------------------------------------------------------
    */

    public function deactivate(
        LeagueSeason $season
    ): LeagueSeason {

        $season->update([
            'is_active' => false,
        ]);

        return $season->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Close
    |--------------------------------------------------------------------------
    */

    public function close(
        LeagueSeason $season
    ): LeagueSeason {

        return DB::transaction(function () use ($season) {

            $season->update([
                'is_active' => false,
                'status' => 'closed',
                'closed_at' => now(),
            ]);

            return $season->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Archive
    |--------------------------------------------------------------------------
    */

    public function archive(
        LeagueSeason $season
    ): LeagueSeason {

        if ($season->is_active) {

            throw ValidationException::withMessages([
                'season' => [
                    'Active season cannot be archived.'
                ]
            ]);
        }

        $season->update([
            'status' => 'archived',
        ]);

        return $season->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Delete
    |--------------------------------------------------------------------------
    */

    public function delete(
        LeagueSeason $season
    ): void {

        if ($season->is_active) {

            throw ValidationException::withMessages([
                'season' => [
                    'Active season cannot be deleted.'
                ]
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent deleting linked seasons
        |--------------------------------------------------------------------------
        */

        if (
            $season->groups()->exists()
            || $season->groupUsers()->exists()
            || $season->histories()->exists()
        ) {
            throw ValidationException::withMessages([
                'season' => [
                    'Season contains linked league data.'
                ]
            ]);
        }

        $season->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    public function getActiveSeasons()
    {
        return LeagueSeason::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where('start_at', '<=', now())
            ->where('end_at', '>=', now())
            ->get();
    }

    public function isSeasonRunning(
        LeagueSeason $season
    ): bool {

        return now()->between(
            $season->start_at,
            $season->end_at
        );
    }

    public function isSeasonExpired(
        LeagueSeason $season
    ): bool {

        return now()->greaterThan(
            $season->end_at
        );
    }

    public function shouldAutoReset(
        LeagueSeason $season
    ): bool {

        return $season->type === 'custom'
            && $season->auto_reset;
    }

    /*
    |--------------------------------------------------------------------------
    | Build Next Period
    |--------------------------------------------------------------------------
    */

    public function buildNextPeriod(
        LeagueSeason $season
    ): array {

        if ($season->type === 'weekly') {

            $nextStart = Carbon::parse($season->end_at)
                ->addSecond()
                ->startOfWeek();

            $nextEnd = $nextStart
                ->copy()
                ->endOfWeek();
        }

        elseif ($season->type === 'monthly') {

            $nextStart = Carbon::parse($season->end_at)
                ->addSecond()
                ->startOfMonth();

            $nextEnd = $nextStart
                ->copy()
                ->endOfMonth();
        }

        else {

            $duration = Carbon::parse($season->start_at)
                ->diffInSeconds($season->end_at);

            $nextStart = Carbon::parse($season->end_at)
                ->addSecond();

            $nextEnd = $nextStart
                ->copy()
                ->addSeconds($duration);
        }

        return [
            'start_at' => $nextStart,
            'end_at' => $nextEnd,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    protected function validateSeason(
        array $data,
        ?string $ignoreId = null
    ): void {

        $startAt = Carbon::parse($data['start_at']);
        $endAt = Carbon::parse($data['end_at']);

        if ($startAt->greaterThanOrEqualTo($endAt)) {

            throw ValidationException::withMessages([
                'end_at' => [
                    'End date must be greater than start date.'
                ]
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent exact duplicate season
        |--------------------------------------------------------------------------
        */

        $duplicate = LeagueSeason::query()

            ->where('type', $data['type'])

            ->whereDate('start_at', $startAt)
            ->whereDate('end_at', $endAt)

            ->when(
                $ignoreId,
                fn($q) => $q->where('id', '!=', $ignoreId)
            )

            ->exists();

        if ($duplicate) {

            throw ValidationException::withMessages([
                'season' => [
                    'Season already exists for this period.'
                ]
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent overlapping active custom seasons
        |--------------------------------------------------------------------------
        */

        if ($data['type'] === 'custom') {

            $overlap = LeagueSeason::query()

                ->where('type', 'custom')

                ->where('status', 'active')

                ->when(
                    $ignoreId,
                    fn($q) => $q->where('id', '!=', $ignoreId)
                )

                ->where(function ($q) use (
                    $startAt,
                    $endAt
                ) {

                    $q->whereBetween(
                        'start_at',
                        [$startAt, $endAt]
                    )

                    ->orWhereBetween(
                        'end_at',
                        [$startAt, $endAt]
                    )

                    ->orWhere(function ($qq) use (
                        $startAt,
                        $endAt
                    ) {

                        $qq->where(
                            'start_at',
                            '<=',
                            $startAt
                        )

                        ->where(
                            'end_at',
                            '>=',
                            $endAt
                        );
                    });
                })

                ->exists();

            if ($overlap) {

                throw ValidationException::withMessages([
                    'season' => [
                        'Another active custom season already overlaps this period.'
                    ]
                ]);
            }
        }
    }
}
