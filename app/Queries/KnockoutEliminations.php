<?php

namespace App\Queries;

use App\Enums\RoundStatus;
use App\Models\Event;
use App\Models\EventScoreType;
use App\Models\Game;
use Illuminate\Database\Eloquent\Collection;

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
 *
 * Only Rounds that have gone Live count. A Draft Round has been played by
 * nobody, and a Drop leaves one that already pairs the team as it is, so
 * counting it would move a Dropped team's exit a Round later than it was.
 *
 * The Games are read once and every view of the Event is worked out from
 * them, so Standings and their movement baseline cost one load between them.
 */
final class KnockoutEliminations
{
    /**
     * @var Collection<int, Game>
     */
    private readonly Collection $games;

    /**
     * @var list<int>
     */
    private readonly array $droppedIds;

    /**
     * @param  Collection<int, EventScoreType>  $scoreTypes  the Event's, ranked ones among them
     */
    public function __construct(Event $event, private readonly Collection $scoreTypes)
    {
        $this->games = Game::query()
            ->select('games.*')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $event->getKey())
            ->where('rounds.status', '!=', RoundStatus::Draft->value)
            ->with(['round', 'attendees', 'scores'])
            ->get();

        $this->droppedIds = $event->attendees()->whereNotNull('dropped_at')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The Round number each Eliminated Attendee went out in, by Attendee id,
     * as things stood at the end of Round $throughRoundNumber, or now.
     *
     * A Drop is read as it stands now, so in a past view it counts only for
     * a team that played nothing after that Round: one that went on to play
     * had not dropped yet.
     *
     * @return array<int, int>
     */
    public function through(?int $throughRoundNumber = null): array
    {
        $eliminatedIn = [];
        $lastPlayedIn = [];

        foreach ($this->games as $game) {
            $roundNumber = $game->round->number;

            foreach ($game->attendees as $attendee) {
                $lastPlayedIn[$attendee->id] = max($lastPlayedIn[$attendee->id] ?? 0, $roundNumber);
            }

            if ($throughRoundNumber !== null && $roundNumber > $throughRoundNumber) {
                continue;
            }

            $goesThroughId = $game->is_bye ? null : $game->goesThroughId($this->scoreTypes);

            if ($goesThroughId === null) {
                continue;
            }

            foreach ($game->attendees as $attendee) {
                if ($attendee->id !== $goesThroughId) {
                    $eliminatedIn[$attendee->id] = $roundNumber;
                }
            }
        }

        foreach ($this->droppedIds as $attendeeId) {
            $lastPlayed = $lastPlayedIn[$attendeeId] ?? null;

            if (isset($eliminatedIn[$attendeeId]) || $lastPlayed === null) {
                continue;
            }

            if ($throughRoundNumber === null || $lastPlayed <= $throughRoundNumber) {
                $eliminatedIn[$attendeeId] = $lastPlayed + 1;
            }
        }

        return $eliminatedIn;
    }
}
