<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Exceptions\CannotCorrectResult;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An Organiser's correction to a Game's Result, attributed to them.
 *
 * In a Knockout, the Game's winner went through to a Round that may already
 * be paired. Once one is, a correction that changes who went through, or
 * leaves the Game level with nobody named, is refused, so the bracket never
 * holds the wrong Attendee (#283 lets a Draft next Round follow instead). One
 * that keeps the same Attendee going through, by the Result or by the
 * Organiser's choice on a level Game, is always accepted. A correction that
 * decides a level Game clears the choice: the Result now says who goes.
 */
class CorrectGameResult
{
    public function __construct(private readonly StoreGameScores $storeGameScores) {}

    /**
     * Under the Game's Round row lock, which naming who goes through and
     * pairing the next Round take too, so the three serialise: whatever this
     * reads of the choice and of the next Round is what stands when it writes.
     * The Game is read again under its own lock, so a choice named since the
     * caller loaded it is the one this clears or judges.
     *
     * @param  array<int, array<int, numeric-string|int|float>>  $scoresByAttendee
     *
     * @throws CannotCorrectResult
     */
    public function execute(Game $game, array $scoresByAttendee, User $correctedBy): void
    {
        DB::transaction(function () use ($game, $scoresByAttendee, $correctedBy): void {
            $round = Round::query()->whereKey($game->round_id)->lockForUpdate()->firstOrFail();
            $game = Game::query()->whereKey($game->getKey())->lockForUpdate()->firstOrFail();
            $event = $round->event;
            $nextRound = $round->number + 1;
            $guardsTheBracket = $event->pairing_format === PairingFormat::Knockout
                && $event->rounds()->where('number', $nextRound)->exists();

            $scoreTypes = $event->scoreTypes()->get();
            $wentThrough = $game->goesThroughId($scoreTypes);

            $this->storeGameScores->execute($game, $scoresByAttendee);

            if ($game->load('scores')->winningAttendeeId($scoreTypes) !== null) {
                $game->advancing_attendee_id = null;
            }

            if ($guardsTheBracket && $game->goesThroughId($scoreTypes) !== $wentThrough) {
                throw CannotCorrectResult::changesWhoWentThrough($nextRound);
            }

            $game->forceFill([
                'edited_by_user_id' => $correctedBy->getKey(),
                'edited_at' => now(),
            ])->save();
        });
    }
}
