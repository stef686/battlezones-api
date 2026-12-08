<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Who went through from a Knockout Game cannot change any more: the next
 * Round has been built on the original winner and has gone past the point
 * where it can simply be paired again.
 */
class BracketHasMovedOn extends RuntimeException
{
    public static function nextRoundUnderWay(): self
    {
        return new self('The next round is under way with the original winner.');
    }

    public static function nextRoundHasResults(): self
    {
        return new self('The next round has results, so who went through can no longer change.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
