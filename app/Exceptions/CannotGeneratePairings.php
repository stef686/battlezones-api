<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The field cannot be paired as it stands.
 *
 * Every case here is something an Organiser can put right — publish the round,
 * chase a table for its result, fix an Attendee's Allegiance — so the message
 * says which, rather than failing as a validation error with no subject.
 */
class CannotGeneratePairings extends RuntimeException
{
    public static function roundNotPublished(int $number): self
    {
        return new self("Round {$number} has not been published yet, so the next Round cannot be paired.");
    }

    public static function resultsOutstanding(int $number): self
    {
        return new self("Round {$number} still has results outstanding, so the next Round cannot be paired.");
    }

    public static function roundCountReached(int $roundCount): self
    {
        return new self("This Event is scheduled for {$roundCount} rounds, which have all been paired.");
    }

    public static function scheduleComplete(): self
    {
        return new self('Every Attendee has met every other.');
    }

    public static function opposedScheduleComplete(): self
    {
        return new self('Every Loyalist has met every Traitor.');
    }

    public static function knockoutHasAWinner(): self
    {
        return new self('The knockout has a winner.');
    }

    /**
     * Every ranked Score Type is level, so nothing says who goes through.
     */
    public static function levelKnockoutGame(?int $tableNumber): self
    {
        return new self("The game on table {$tableNumber} is level on every ranked score. An organiser has to name who goes through from it.");
    }

    /**
     * With no ranked Score Type every Game is level, so an Organiser names
     * every winner: allowed, and this says which is still waiting.
     */
    public static function nothingRanksAKnockoutGame(?int $tableNumber): self
    {
        return new self("No score type ranks this event, so an organiser names who goes through from each game. Table {$tableNumber} is still waiting.");
    }

    public static function tooFewAttendees(): self
    {
        return new self('There are too few Attendees to pair a Round.');
    }

    public static function allegianceMissing(int $count): self
    {
        return new self("{$count} Attendee(s) have no Allegiance, so this Event's Games cannot be opposed.");
    }

    public static function allegianceOneSided(): self
    {
        return new self('Every Attendee shares one Allegiance, so no Game can be opposed.');
    }

    public static function notADraft(int $number): self
    {
        return new self("Round {$number} has been published, so it cannot be paired again. Unpublish it first.");
    }

    public static function notTheLatestRound(int $number): self
    {
        return new self("Round {$number} is not the latest Round, so it cannot be paired again.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
