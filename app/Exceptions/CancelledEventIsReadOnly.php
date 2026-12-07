<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Somebody tried to change something in a Cancelled Event.
 *
 * A Cancelled Event stands as the record of what was there, so nothing in it
 * changes for anyone — Players, co-Organisers and the Lead alike. Only an
 * admin, in Filament, can put a mistaken cancel right.
 */
class CancelledEventIsReadOnly extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This event was cancelled, so nothing in it can change.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
