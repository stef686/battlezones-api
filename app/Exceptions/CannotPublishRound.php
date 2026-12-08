<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The Round cannot go Live as it stands.
 *
 * A Round Robin's Round 1 fixes the field the whole schedule is derived from
 * (ADR 0007). Publishing one that misses an Attendee who entered, or still
 * places one who dropped, since it was paired would fix the wrong field, so
 * the Organiser is sent to Pair again first.
 */
class CannotPublishRound extends RuntimeException
{
    public static function fieldChanged(): self
    {
        return new self('The field has changed since Round 1 was paired. Pair it again before publishing.');
    }

    public static function sidesChanged(): self
    {
        return new self('An Allegiance has changed since this round was paired. Pair it again before publishing.');
    }

    public static function notARoundRobin(): self
    {
        return new self('Only a Round Robin can publish every round at once.');
    }

    public static function roundOneNotPaired(): self
    {
        return new self('Pair Round 1 before publishing every round.');
    }

    public static function everyRoundPublished(): self
    {
        return new self('Every round is already published.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
