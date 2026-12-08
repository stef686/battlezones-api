<?php

namespace App\Queries;

use App\Models\Event;
use App\Models\Game;

/**
 * The Round each Attendee of a Knockout was Eliminated in, derived from the
 * Games rather than stored, as Standings are.
 *
 * An Attendee is Eliminated in the Round of the Game they did not go through
 * from (`Game::goesThroughId()`: the Result, or the Organiser's choice on a
 * level Game). A Dropped Attendee not otherwise Eliminated is Eliminated in
 * the Round they would next have played, the one after their last Game. An
 * Attendee with neither is still in: a level Game awaiting the Organiser's
 * choice leaves both still in.
 */
final class KnockoutEliminations
{
    /**
     * @return array<int, int> the Round number each Eliminated Attendee went out in, by Attendee id
     */
    public static function forEvent(Event $event, ?int $throughRoundNumber = null): array
    {
        $games = Game::query()
            ->select('games.*')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $event->getKey())
            ->when($throughRoundNumber !== null, fn ($query) => $query->where('rounds.number', '<=', $throughRoundNumber))
            ->with(['round', 'attendees', 'scores'])
            ->get();

        $scoreTypes = $event->scoreTypes()->get();
        $eliminatedIn = [];
        $lastPlayedIn = [];

        foreach ($games as $game) {
            $roundNumber = $game->round->number;

            foreach ($game->attendees as $attendee) {
                $lastPlayedIn[$attendee->id] = max($lastPlayedIn[$attendee->id] ?? 0, $roundNumber);
            }

            $goesThroughId = $game->is_bye ? null : $game->goesThroughId($scoreTypes);

            if ($goesThroughId === null) {
                continue;
            }

            foreach ($game->attendees as $attendee) {
                if ($attendee->id !== $goesThroughId) {
                    $eliminatedIn[$attendee->id] = $roundNumber;
                }
            }
        }

        $dropped = $event->attendees()->whereNotNull('dropped_at')->pluck('id');

        foreach ($dropped as $attendeeId) {
            if (! isset($eliminatedIn[$attendeeId]) && isset($lastPlayedIn[$attendeeId])) {
                $eliminatedIn[$attendeeId] = $lastPlayedIn[$attendeeId] + 1;
            }
        }

        return $eliminatedIn;
    }
}
