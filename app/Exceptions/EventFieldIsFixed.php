<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Somebody tried to enter an Event whose field can no longer change.
 *
 * A Round Robin's whole schedule follows from the field Round 1 was paired
 * from, so once that Round is Live a newcomer has nowhere in it to go. The
 * Organiser cannot squeeze one in either: there is no slot to squeeze into.
 */
class EventFieldIsFixed extends RuntimeException
{
    public static function roundRobin(): self
    {
        return new self("Round 1 is under way — a round robin can't take new entries.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 403);
    }
}
