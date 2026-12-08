<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Exceptions\BracketHasMovedOn;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An Organiser's correction to a Game's Result, attributed to them.
 *
 * In a Knockout, the Game's winner went through to a Round that may already
 * be paired. A correction that keeps the same Attendee going through, by the
 * Result or by the Organiser's choice on a level Game, is always accepted,
 * whatever that Round's state. One that changes who went through, or leaves
 * the Game level with nobody named, is followed by the next Round while it
 * is a Draft, which is paired again with the new winner, and refused once it
 * is Live or has results (`FollowBracket`). A correction that decides a level
 * Game clears the choice: the Result now says who goes.
 */
class CorrectGameResult
{
    public function __construct(
        private readonly StoreGameScores $storeGameScores,
        private readonly FollowBracket $followBracket,
    ) {}

    /**
     * Under the next Round's row lock and then the Game's Round's, the order
     * Pair again takes them in, which naming who goes through and pairing the
     * next Round also take, so all of them serialise: whatever this reads of
     * the choice and of the next Round is what stands when it writes. The
     * Game is read again under its own lock, so a choice named since the
     * caller loaded it is the one this clears or judges.
     *
     * $advancingAttendeeId is who goes through should the corrected Result be
     * level, said with it so a level correction can be made while a Draft
     * next Round waits on someone for the slot. A Result that decides the
     * Game ignores it.
     *
     * @param  array<int, array<int, numeric-string|int|float>>  $scoresByAttendee
     *
     * @throws BracketHasMovedOn
     */
    public function execute(Game $game, array $scoresByAttendee, User $correctedBy, ?int $advancingAttendeeId = null): void
    {
        DB::transaction(function () use ($game, $scoresByAttendee, $correctedBy, $advancingAttendeeId): void {
            $round = Round::query()->findOrFail($game->round_id);
            $event = $round->event;
            $isKnockout = $event->pairing_format === PairingFormat::Knockout;

            $nextRound = $isKnockout ? $this->followBracket->lockNextRound($round) : null;
            Round::query()->whereKey($round->getKey())->lockForUpdate()->firstOrFail();
            $game = Game::query()->whereKey($game->getKey())->lockForUpdate()->firstOrFail();

            $scoreTypes = $event->scoreTypes()->get();
            $wentThrough = $game->goesThroughId($scoreTypes);

            $this->storeGameScores->execute($game, $scoresByAttendee);

            if ($game->load('scores')->winningAttendeeId($scoreTypes) !== null) {
                $game->advancing_attendee_id = null;
            } elseif ($isKnockout && $advancingAttendeeId !== null) {
                $game->advancing_attendee_id = $advancingAttendeeId;
            }

            $goesThroughId = $game->goesThroughId($scoreTypes);
            $changesWhoWentThrough = $isKnockout && $goesThroughId !== $wentThrough;

            if ($changesWhoWentThrough) {
                $this->followBracket->ensureCanFollow($nextRound, $goesThroughId);
            }

            $game->forceFill([
                'edited_by_user_id' => $correctedBy->getKey(),
                'edited_at' => now(),
            ])->save();

            if ($changesWhoWentThrough) {
                $this->followBracket->follow($nextRound);
            }
        });
    }
}
