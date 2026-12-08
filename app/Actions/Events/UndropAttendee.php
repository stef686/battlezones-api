<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reverse a Drop: a mistaken one, or a Player back after lunch.
 *
 * Pairing includes the Attendee again from the next Round generated. Nothing
 * is backfilled for Rounds it sat out — it simply was not in them.
 *
 * A Knockout is the exception: a Dropped Attendee's place in the next Round
 * goes to the opponent it strands, as a Bye. While that Round is a Draft,
 * reversing the Drop and pairing it again puts the Attendee back; once it is
 * Live, the place has gone, and reversal is refused.
 */
class UndropAttendee
{
    /**
     * @throws ValidationException
     */
    public function execute(EventAttendee $attendee): void
    {
        DB::transaction(function () use ($attendee): void {
            $this->ensurePlaceIsStillTheirs($attendee);

            // Conditional on the row being Dropped, so it is the whole check:
            // an Attendee not Dropped, or undropped a moment ago by someone
            // else, changes no row.
            $undropped = EventAttendee::query()
                ->whereKey($attendee->getKey())
                ->whereNotNull('dropped_at')
                ->update(['dropped_at' => null]);

            if ($undropped === 0) {
                throw ValidationException::withMessages([
                    'attendee' => 'This team has not been dropped.',
                ]);
            }
        });

        $attendee->refresh();
    }

    /**
     * Only an Attendee who went through from their last Game, or whose last
     * Game is still undecided, has a place in the Round after it: one knocked
     * out there had none to lose. That Round is read under the row lock
     * publishing takes, so a reversal and a publish serialise: either the
     * Round is still a Draft here, or this sees it Live.
     *
     * @throws ValidationException
     */
    private function ensurePlaceIsStillTheirs(EventAttendee $attendee): void
    {
        $event = $attendee->event;

        if ($event->pairing_format !== PairingFormat::Knockout) {
            return;
        }

        $lastGame = $attendee->games()
            ->select('games.*')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->orderByDesc('rounds.number')
            ->with(['round', 'attendees', 'scores'])
            ->first();

        $goesThroughId = $lastGame?->goesThroughId($event->scoreTypes()->get());

        if (! $lastGame instanceof Game || ($goesThroughId !== null && $goesThroughId !== $attendee->getKey())) {
            return;
        }

        $nextRound = Round::query()
            ->where('event_id', $event->getKey())
            ->where('number', $lastGame->round->number + 1)
            ->lockForUpdate()
            ->first();

        if ($nextRound?->isLive() === true) {
            throw ValidationException::withMessages([
                'attendee' => 'Their place in the next round has gone to someone else.',
            ]);
        }
    }
}
