<?php

namespace App\Services;

/**
 * Every Round of a Round Robin that opposes two sides: each member of one
 * meets each member of the other exactly once, and never their own side.
 *
 * The smaller side stays in place while the larger rotates one seat a Round,
 * so in Round k the smaller side's i-th member meets the larger side's
 * ((i + k − 1) mod L)-th, L being the larger side's size. That takes L Rounds
 * of as many Games as the smaller side has members; the rest of the larger
 * side sit each Round out on a Bye, L − S of them each. Equal sides play S
 * Rounds with no Byes.
 *
 * Pure and deterministic, as `RoundRobinSchedule` is: the same sides in the
 * same order always give the same schedule (ADR 0007).
 *
 * @template TEntrant
 */
final class OpposedRoundRobinSchedule
{
    /**
     * @param  list<TEntrant>  $sideA  in a stable order; first in every Game
     * @param  list<TEntrant>  $sideB  in a stable order
     */
    public function __construct(
        private readonly array $sideA,
        private readonly array $sideB,
    ) {}

    /**
     * How many Rounds it takes for every member of one side to meet every
     * member of the other: the larger side's size.
     */
    public function length(): int
    {
        return self::lengthFor(count($this->sideA), count($this->sideB));
    }

    /**
     * The length of the schedule sides of these sizes yield, for a caller
     * that has counted them without loading them.
     */
    public static function lengthFor(int $sideA, int $sideB): int
    {
        return min($sideA, $sideB) === 0 ? 0 : max($sideA, $sideB);
    }

    /**
     * The Games and Byes of Round $number, counted from 1. Past the
     * schedule's length it starts again from the beginning.
     *
     * @return array{pairs: list<array{TEntrant, TEntrant}>, byes: list<TEntrant>}
     */
    public function round(int $number): array
    {
        $aIsLarger = count($this->sideA) >= count($this->sideB);
        $larger = $aIsLarger ? $this->sideA : $this->sideB;
        $smaller = $aIsLarger ? $this->sideB : $this->sideA;
        $length = count($larger);

        $pairs = [];
        $meeting = [];

        foreach ($smaller as $index => $entrant) {
            $seat = ($index + $number - 1) % $length;
            $meeting[$seat] = true;
            $pairs[] = $aIsLarger ? [$larger[$seat], $entrant] : [$entrant, $larger[$seat]];
        }

        $byes = [];

        foreach ($larger as $seat => $entrant) {
            if (! isset($meeting[$seat])) {
                $byes[] = $entrant;
            }
        }

        return ['pairs' => $pairs, 'byes' => $byes];
    }
}
