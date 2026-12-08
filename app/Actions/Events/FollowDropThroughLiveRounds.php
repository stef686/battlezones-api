<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Keep a Round Robin's published Rounds true to a Drop and its reversal.
 *
 * Publish all puts Rounds Live before anyone can play them, so a Drop cannot
 * wait for the next Round to be paired, as it does elsewhere (#275): those
 * Rounds already exist. Each Live Round after the current one is rewritten
 * as pairing it now would give it. A Game of the Dropped Attendee with no
 * Result becomes a Bye for the opponent it strands, Match Points awarded,
 * and a Bye of their own goes. Reversing the Drop puts the scheduled Game
 * back, provided nobody has entered a score on the Bye it became.
 *
 * The current Round is left alone, as a Drop leaves any Round being played:
 * its Game is settled through the ordinary correction path. Games with a
 * Result are never touched. A Game that becomes a Bye keeps no table, so its
 * table number is left free rather than every later table moved.
 *
 * Called inside the Drop's transaction, with the Event's row locked first.
 */
class FollowDropThroughLiveRounds
{
    public function __construct(private readonly StoreGameScores $storeGameScores) {}

    public function dropped(EventAttendee $attendee): void
    {
        foreach ($this->roundsAhead($attendee->event) as $round) {
            $game = $this->unplayedGameOf($round, $attendee);

            if (! $game instanceof Game) {
                continue;
            }

            if ($game->is_bye) {
                $game->delete();

                continue;
            }

            $game->attendees()->detach($attendee->getKey());
            $game->update(['is_bye' => true, 'table_number' => null]);
            $this->storeGameScores->awardByeWin($game);
        }
    }

    public function undropped(EventAttendee $attendee): void
    {
        $event = $attendee->event;
        $rounds = $this->roundsAhead($event);

        if ($rounds->isEmpty()) {
            return;
        }

        $schedule = $event->roundRobinSchedule($event->roundOneField());

        foreach ($rounds as $round) {
            if ($round->games()->whereHas('attendees', fn (Builder $query) => $query->whereKey($attendee->getKey()))->exists()) {
                continue;
            }

            $pair = $this->scheduledPair($schedule->round($round->number), $attendee);
            $opponent = $pair === null ? null : ($pair[0]->is($attendee) ? $pair[1] : $pair[0]);

            if ($pair === null || $opponent === null || $opponent->isDropped()) {
                $this->giveBye($round, $attendee);

                continue;
            }

            $strandedOn = $this->unplayedGameOf($round, $opponent);

            if ($strandedOn?->is_bye === true) {
                $this->restoreGame($round, $strandedOn, $pair);
            }
        }
    }

    /**
     * The Live Rounds after the current one. Nothing outside a Round Robin
     * publishes a Round ahead of the one being played. The Event's row lock,
     * which a Result takes too, keeps a Result from landing on a Game while
     * it is rewritten here.
     *
     * @return Collection<int, Round>
     */
    private function roundsAhead(Event $event): Collection
    {
        $current = $event->currentRound();

        if ($event->pairing_format !== PairingFormat::RoundRobin || $current === null) {
            return new Collection();
        }

        return $event->rounds()->live()
            ->where('number', '>', $current->number)
            ->orderBy('number')
            ->get();
    }

    private function unplayedGameOf(Round $round, EventAttendee $attendee): ?Game
    {
        return $round->games()
            ->whereNull('submitted_at')
            ->whereHas('attendees', fn (Builder $query) => $query->whereKey($attendee->getKey()))
            ->first();
    }

    /**
     * The Game the schedule puts this Attendee in for a Round, in its order,
     * or null where it gives them the Bye.
     *
     * @param  array{pairs: list<array{EventAttendee, EventAttendee}>, byes: list<EventAttendee>}  $slot
     * @return array{EventAttendee, EventAttendee}|null
     */
    private function scheduledPair(array $slot, EventAttendee $attendee): ?array
    {
        foreach ($slot['pairs'] as $pair) {
            if ($pair[0]->is($attendee) || $pair[1]->is($attendee)) {
                return $pair;
            }
        }

        return null;
    }

    private function giveBye(Round $round, EventAttendee $attendee): void
    {
        $game = $round->games()->create(['table_number' => null, 'is_bye' => true]);
        $game->attendees()->attach($attendee->getKey());

        $this->storeGameScores->awardByeWin($game);
    }

    /**
     * The Bye the Drop left goes back to being the scheduled Game, at the
     * next free table: the opponent's table may since have gone to nobody,
     * but other tables in the Round are not moved to make room. Both
     * Attendees are seated afresh in the schedule's order, as pairing the
     * Round would seat them.
     *
     * @param  array{EventAttendee, EventAttendee}  $pair
     */
    private function restoreGame(Round $round, Game $bye, array $pair): void
    {
        $bye->scores()->delete();
        $bye->update([
            'is_bye' => false,
            'table_number' => ((int) $round->games()->max('table_number')) + 1,
        ]);
        $bye->attendees()->sync([]);
        $bye->attendees()->attach([$pair[0]->getKey(), $pair[1]->getKey()]);
    }
}
