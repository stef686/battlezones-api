<?php

namespace App\Services;

/**
 * Every Round of a Round Robin, by the circle method.
 *
 * The first entrant stays put while the rest rotate one place a Round, and
 * each Round pairs the arrangement end to end, so across the schedule every
 * entrant meets every other exactly once. An odd field is padded with an
 * empty seat: whoever faces it sits that Round out on a Bye, once each.
 *
 * Pure and deterministic: the same field in the same order always gives the
 * same schedule, which is what lets a Round be derived again rather than
 * stored (ADR 0007).
 *
 * @template TEntrant
 */
final class RoundRobinSchedule
{
    /**
     * @param  list<TEntrant>  $field  in a stable order, which fixes the schedule
     */
    public function __construct(private readonly array $field) {}

    /**
     * How many Rounds it takes for everyone to meet everyone: one fewer than
     * the field when it is even, the field itself when it is odd.
     */
    public function length(): int
    {
        return self::lengthFor(count($this->field));
    }

    /**
     * The length of the schedule a field of this size yields, for a caller
     * that has counted the field without loading it.
     */
    public static function lengthFor(int $fieldSize): int
    {
        if ($fieldSize < 2) {
            return 0;
        }

        return $fieldSize % 2 === 0 ? $fieldSize - 1 : $fieldSize;
    }

    /**
     * The Games and Byes of Round $number, counted from 1. Past the
     * schedule's length it starts again from the beginning: Round S + 1 is
     * Round 1 once more.
     *
     * @return array{pairs: list<array{TEntrant, TEntrant}>, byes: list<TEntrant>}
     */
    public function round(int $number): array
    {
        $seats = $this->field;

        if (count($seats) % 2 === 1) {
            $seats[] = null;
        }

        $seatCount = count($seats);
        $fixed = array_shift($seats);
        $turn = ($number - 1) % ($seatCount - 1);

        $arrangement = [
            $fixed,
            ...array_slice($seats, $seatCount - 1 - $turn),
            ...array_slice($seats, 0, $seatCount - 1 - $turn),
        ];

        $pairs = [];
        $byes = [];

        for ($index = 0; $index < intdiv($seatCount, 2); $index++) {
            $home = $arrangement[$index];
            $away = $arrangement[$seatCount - 1 - $index];

            if ($home === null || $away === null) {
                $byes[] = $home ?? $away;

                continue;
            }

            $pairs[] = [$home, $away];
        }

        return ['pairs' => $pairs, 'byes' => $byes];
    }
}
