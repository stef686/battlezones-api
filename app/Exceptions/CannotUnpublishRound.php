<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The Round cannot go back to Draft while a Round after it stays Live.
 *
 * A Round Robin may publish every Round at once. Unpublishing one in the
 * middle would leave a Draft between Live Rounds, which nothing else in the
 * Event allows for, so the latest goes first.
 */
class CannotUnpublishRound extends RuntimeException
{
    public static function laterRoundLive(int $number, int $later): self
    {
        return new self("Round {$later} is published after Round {$number}. Unpublish it first.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
