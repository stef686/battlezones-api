<?php

namespace App\Actions\Events;

use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Round;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reverse a Drop: a mistaken one, or a Player back after lunch.
 *
 * Pairing includes the Attendee again from the next Round generated. Nothing
 * is backfilled for Rounds it sat out — it simply was not in them. A Round
 * Robin's Rounds published ahead get its scheduled Games back where nobody
 * has scored the Bye they became (`FollowDropThroughLiveRounds`).
 *
 * A Knockout is the exception: a Dropped Attendee's place in the next Round
 * goes to the opponent it strands, as a Bye. While that Round is a Draft,
 * reversing the Drop pairs it again in the same transaction, so the Attendee
 * is back in their place and a stale Draft can never be published around
 * them. Once it is Live, the place has gone, and reversal is refused. One
 * knocked out in their last Game had no place to lose and is let through.
 */
class UndropAttendee
{
    public function __construct(
        private readonly GenerateRoundPairings $generateRoundPairings,
        private readonly FollowDropThroughLiveRounds $followDropThroughLiveRounds,
    ) {}

    /**
     * The Event's row is locked first, as everything that locks both takes
     * them. The Attendee's row next, so whether it is Dropped is
     * answered before anything else is read or locked. The Knockout Round
     * holding its place is then read under the row lock publishing takes, so
     * a reversal and a publish serialise: the Round is either still a Draft
     * here, and is paired again, or seen Live.
     *
     * @throws ValidationException
     */
    public function execute(EventAttendee $attendee): void
    {
        DB::transaction(function () use ($attendee): void {
            Event::query()->whereKey($attendee->event_id)->lockForUpdate()->first();

            $current = EventAttendee::query()->whereKey($attendee->getKey())->lockForUpdate()->firstOrFail();

            if (! $current->isDropped()) {
                throw ValidationException::withMessages([
                    'attendee' => 'This team has not been dropped.',
                ]);
            }

            $placeHeldIn = $this->knockoutRoundHoldingPlace($current);

            if ($placeHeldIn?->isLive() === true) {
                throw ValidationException::withMessages([
                    'attendee' => 'Their place in the next round has gone to someone else.',
                ]);
            }

            $current->forceFill(['dropped_at' => null])->save();

            if ($placeHeldIn instanceof Round) {
                $this->generateRoundPairings->regenerate($placeHeldIn);
            }

            $this->followDropThroughLiveRounds->undropped($current);
        });

        $attendee->refresh();
    }

    private function knockoutRoundHoldingPlace(EventAttendee $attendee): ?Round
    {
        $number = $attendee->nextKnockoutRoundNumber();

        if ($number === null) {
            return null;
        }

        return Round::lockNumbered($attendee->event_id, $number);
    }
}
