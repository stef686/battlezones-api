<?php

use App\Enums\EventStatus;

/**
 * The statuses in which an Event exists only for its Organisers: every read
 * of it lets them in and 404s everyone else, its own Players included. Only
 * Draft: a Cancelled Event stays readable by link as the record of what was
 * there (#266).
 */
dataset('hidden event statuses', [
    'draft' => [EventStatus::Draft],
]);
