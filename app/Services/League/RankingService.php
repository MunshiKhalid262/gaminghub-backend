<?php

namespace App\Services\League;

use Illuminate\Support\Collection;

class RankingService
{
    const TYPE_DENSE = 'dense';
    const TYPE_COMPETITION = 'competition';
    const TYPE_SEQUENTIAL = 'sequential';

    public function rank(
        Collection $rows,
        string $pointsField,
        string $type = self::TYPE_DENSE
    ): Collection {

        return match ($type) {
            self::TYPE_DENSE => $this->dense($rows, $pointsField),
            self::TYPE_COMPETITION => $this->competition($rows, $pointsField),
            self::TYPE_SEQUENTIAL => $this->sequential($rows),
            default => throw new \InvalidArgumentException("Invalid ranking type")
        };
    }

    private function dense(Collection $rows, string $field): Collection
    {
        $rank = 0;
        $prev = null;

        return $rows->map(function ($row) use (&$rank, &$prev, $field) {

            if ($prev !== $row->$field) {
                $rank++;
            }

            $prev = $row->$field;
            $row->setRelation('computed_rank', $rank);

            return $row;
        });
    }

    private function competition(Collection $rows, string $field): Collection
    {
        $rank = 0;
        $position = 0;
        $prev = null;

        return $rows->map(function ($row) use (&$rank, &$position, &$prev, $field) {

            $position++;

            if ($prev !== $row->$field) {
                $rank = $position;
            }

            $prev = $row->$field;
            $row->setRelation('computed_rank', $rank);

            return $row;
        });
    }

    private function sequential(Collection $rows): Collection
    {
        return $rows->values()->map(function ($row, $i) {
            $row->computed_rank = $i + 1;
            return $row;
        });
    }
}
