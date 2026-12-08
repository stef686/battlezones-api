<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Exceptions\CannotNameAdvancingAttendee;
use App\Models\Game;
use Illuminate\Support\Facades\DB;

/**
 * An Organiser names who goes through from a level Knockout Game.
 *
 * The ranking order is the Knockout tiebreak: only a Game level on every
 * ranked Score Type is the Organiser's to settle, and naming someone on any
 * other is refused. The choice sits beside the Result and never touches it,
 * so the Game still stands as a draw. It can change freely until the next
 * Round is paired; changing it after that is a Correction (#283).
 */
class NameAdvancingAttendee
{
    /**
     * Checked under the Game's row lock, so two Organisers naming at once
     * land one after the other, and a next Round paired meanwhile is seen.
     *
     * @throws CannotNameAdvancingAttendee
     */
    public function execute(Game $game, int $attendeeId): Game
    {
        return DB::transaction(function () use ($game, $attendeeId): Game {
            $game = Game::query()->whereKey($game->getKey())->lockForUpdate()->firstOrFail();
            $round = $game->round;
            $event = $round->event;

            if ($event->pairing_format !== PairingFormat::Knockout) {
                throw CannotNameAdvancingAttendee::notAKnockout();
            }

            if (! $game->isLevel($event->scoreTypes()->get())) {
                throw CannotNameAdvancingAttendee::notLevel();
            }

            if ($event->rounds()->where('number', $round->number + 1)->exists()) {
                throw CannotNameAdvancingAttendee::nextRoundPaired($round->number + 1);
            }

            $game->forceFill(['advancing_attendee_id' => $attendeeId])->save();

            return $game;
        });
    }
}
