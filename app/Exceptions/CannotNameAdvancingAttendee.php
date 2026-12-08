<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Nobody can be named to go through from this Game, or not any more.
 *
 * Only a played Knockout Game level on every ranked Score Type is the
 * Organiser's to settle: anywhere else the Result already says who went
 * through, or there is no going through at all.
 */
class CannotNameAdvancingAttendee extends RuntimeException
{
    public static function notAKnockout(): self
    {
        return new self('Only a knockout game has someone who goes through.');
    }

    public static function notLevel(): self
    {
        return new self('This game is not level, so its result already says who goes through.');
    }

    public static function nextRoundPaired(int $nextRound): self
    {
        return new self("Round {$nextRound} has been paired, so who went through from this game can no longer change.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
