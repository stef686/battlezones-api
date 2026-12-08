<?php

namespace App\Services;

/**
 * The shape of a Knockout: how big its bracket is, how many Rounds it runs,
 * and where Round 1 puts each entrant.
 *
 * A bracket has a power-of-two number of places. Where the field falls short,
 * the places left over are Byes, all of them in Round 1, so Round 2 is a power
 * of two and nobody waits on a Bye later. Round 1 has one slot for each pair
 * of places, and the winners of slots 2j and 2j + 1 meet in slot j of the next
 * Round, so the whole path to the final is fixed once Round 1 is.
 *
 * Pure: the caller shuffles the field, so the draw is random and this is not.
 */
final class KnockoutBracket
{
    /**
     * How many Rounds a field of this size needs to leave one entrant:
     * ⌈log₂ N⌉, so 8 entrants run 3 Rounds and 9 run 4.
     */
    public static function roundCountFor(int $fieldSize): int
    {
        $rounds = 0;

        while ((1 << $rounds) < $fieldSize) {
            $rounds++;
        }

        return $rounds;
    }

    /**
     * Round 1's slots, in bracket order: each a Game of two entrants, or a Bye
     * for one, with the second place empty.
     *
     * The slots given Byes are those standard seeding hands its top seeds, so
     * the Byes are spread across the bracket: while there are no more of them
     * than Games, every Bye-holder meets a Round 1 winner in Round 2.
     *
     * @template TEntrant
     *
     * @param  list<TEntrant>  $field  in draw order: the first entrants take the Byes
     * @return list<array{TEntrant, TEntrant|null}>
     */
    public static function roundOne(array $field): array
    {
        $slotCount = (1 << self::roundCountFor(count($field))) >> 1;
        $byeCount = 2 * $slotCount - count($field);

        $slots = [];
        $next = 0;

        foreach (self::seedOrder($slotCount) as $slot => $seed) {
            if ($seed <= $byeCount) {
                $slots[$slot] = [$field[$next++], null];
            }
        }

        foreach (self::seedOrder($slotCount) as $slot => $seed) {
            if ($seed > $byeCount) {
                $slots[$slot] = [$field[$next++], $field[$next++]];
            }
        }

        ksort($slots);

        return array_values($slots);
    }

    /**
     * The seed each slot of a bracket this many slots wide holds, in slot
     * order: 1 and 2 at opposite ends, and every pair of neighbours adding up
     * to one more than the width, so the top seeds meet the bottom ones first.
     *
     * @return list<int>
     */
    private static function seedOrder(int $slotCount): array
    {
        $order = [1];

        while (count($order) < $slotCount) {
            $width = count($order) * 2;
            $order = array_merge(...array_map(fn (int $seed): array => [$seed, $width + 1 - $seed], $order));
        }

        return $order;
    }
}
