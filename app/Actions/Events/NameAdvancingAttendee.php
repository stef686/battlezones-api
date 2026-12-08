<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Exceptions\BracketHasMovedOn;
use App\Exceptions\CannotNameAdvancingAttendee;
use App\Models\Game;
use App\Models\Round;
use Illuminate\Support\Facades\DB;

/**
 * An Organiser names who goes through from a level Knockout Game.
 *
 * The ranking order is the Knockout tiebreak: only a Game level on every
 * ranked Score Type is the Organiser's to settle, and naming someone on any
 * other is refused. The choice sits beside the Result and never touches it,
 * so the Game still stands as a draw. Changing it once the next Round exists
 * changes who went through, so it follows `FollowBracket`: a Draft next
 * Round is paired again with the new choice, a Live one refuses it.
 */
class NameAdvancingAttendee
{
    public function __construct(private readonly FollowBracket $followBracket) {}

    /**
     * Under the next Round's row lock and then the Game's Round's, the order
     * Pair again, pairing the next Round and correcting a Result take them in:
     * two Organisers naming at once land one after the other, and the next
     * Round is either paired before this reads it, and followed, or waits and
     * pairs the Attendee named here.
     *
     * @throws CannotNameAdvancingAttendee
     * @throws BracketHasMovedOn
     */
    public function execute(Game $game, int $attendeeId): Game
    {
        return DB::transaction(function () use ($game, $attendeeId): Game {
            $round = Round::query()->findOrFail($game->round_id);
            $event = $round->event;

            if ($event->pairing_format !== PairingFormat::Knockout) {
                throw CannotNameAdvancingAttendee::notAKnockout();
            }

            $nextRound = $this->followBracket->lockNextRound($round);
            Round::query()->whereKey($round->getKey())->lockForUpdate()->firstOrFail();
            $game = Game::query()->whereKey($game->getKey())->lockForUpdate()->firstOrFail();

            if (! $game->isLevel($event->scoreTypes()->get())) {
                throw CannotNameAdvancingAttendee::notLevel();
            }

            if ($game->advancing_attendee_id === $attendeeId) {
                return $game;
            }

            $this->followBracket->ensureCanFollow($nextRound, $attendeeId);

            $game->forceFill(['advancing_attendee_id' => $attendeeId])->save();

            $this->followBracket->follow($nextRound);

            return $game;
        });
    }
}
