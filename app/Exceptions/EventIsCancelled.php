<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Somebody tried to enter, be added to or be invited into a Cancelled Event.
 *
 * A Cancelled Event is readable by anyone holding its link, so unlike a Draft
 * the refusal is seen by Players too, and says why.
 */
class EventIsCancelled extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This event was cancelled, so nobody can enter it.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
