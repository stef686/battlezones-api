<?php

use App\Enums\EventStatus;

/**
 * The statuses in which an Event's Rounds are its Organisers' alone: every
 * one before it is under way. Published is among them because nothing moves
 * an Event to Active by itself. A Cancelled Event's Rounds are everyone's,
 * as the record of what was played (#266).
 */
dataset('statuses before rounds are public', [
    'draft' => [EventStatus::Draft],
    'published' => [EventStatus::Published],
]);
