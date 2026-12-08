<?php

namespace App\Actions\Events;

use App\Exceptions\BracketHasMovedOn;
use App\Models\Round;

/**
 * Keep a Knockout's next Round in step when who went through from a Game in
 * the Round before it changes, by a Correction or by a change to the
 * Organiser's choice on a level Game.
 *
 * Before the next Round exists there is nothing to follow. While it is a
 * Draft it is paired again, in the caller's transaction, so the new winner
 * takes the slot; the bracket is fixed, so nothing else moves. Once it is
 * Live the change is refused until the Organiser unpublishes it, which only a
 * Round with no results allows; once it has results it is refused for good.
 * A change that leaves the same Attendee going through is the caller's to let
 * through without asking.
 */
class FollowBracket
{
    public function __construct(private readonly GenerateRoundPairings $generateRoundPairings) {}

    /**
     * The Round after $round, under the row lock pairing it again takes, so a
     * publish or a Pair again either lands before this reads it or waits. To
     * be called before the caller locks $round itself: Pair again locks the
     * later Round before the earlier one, and so must everyone else.
     */
    public function lockNextRound(Round $round): ?Round
    {
        return Round::lockNumbered($round->event_id, $round->number + 1);
    }

    /**
     * Whether the next Round can take the change: $goesThroughId is who goes
     * through once it is made. A Draft can only be paired again with
     * someone in the slot, so a change that leaves the Game level with
     * nobody named is refused while there is a next Round to follow it.
     *
     * @throws BracketHasMovedOn
     */
    public function ensureCanFollow(?Round $nextRound, ?int $goesThroughId): void
    {
        if ($nextRound === null) {
            return;
        }

        if ($nextRound->hasResults()) {
            throw BracketHasMovedOn::nextRoundHasResults();
        }

        if ($nextRound->isLive()) {
            throw BracketHasMovedOn::nextRoundUnderWay();
        }

        if ($goesThroughId === null) {
            throw BracketHasMovedOn::levelWithNobodyNamed();
        }
    }

    /**
     * Pair the Draft next Round again, once the change it follows is written.
     */
    public function follow(?Round $nextRound): void
    {
        if ($nextRound !== null) {
            $this->generateRoundPairings->regenerate($nextRound);
        }
    }
}
