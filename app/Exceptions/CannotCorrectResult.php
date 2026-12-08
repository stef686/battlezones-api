<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The correction would contradict a Round already built on the Result.
 */
class CannotCorrectResult extends RuntimeException
{
    public static function changesWhoWentThrough(int $nextRound): self
    {
        return new self("Round {$nextRound} has been paired with the original winner, so this result can no longer change who went through.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
