<?php

use App\Actions\Events\DropAttendee;
use App\Actions\Events\StoreGameScores;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;
use Illuminate\Support\Facades\DB;

/**
 * A Knockout Event with visible Standings, ranked on Match Points then
 * Victory Points.
 */
function knockoutWithStandings(int $fieldSize): Event
{
    $event = pairableEvent(['standings_visible' => true]);
    $event->update(['pairing_format' => PairingFormat::Knockout]);

    EventAttendee::factory()->count($fieldSize)->for($event)->withMember()->create();

    return $event;
}

/**
 * Pair the next Round and play it out, the lower id winning every Game
 * unless $winner names another. Every loser scores differently, so a
 * Victory Points tiebreak would separate any two of them.
 *
 * @param  (Closure(Game): int)|null  $winner
 */
function playNextKnockoutRound(Event $event, ?Closure $winner = null): Round
{
    $round = generatePairings($event);
    $round->update(['status' => RoundStatus::Live]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    $round->games()->where('is_bye', false)->with('attendees')->get()
        ->each(function (Game $game) use ($victoryPoints, $winner): void {
            $winnerId = $winner !== null ? $winner($game) : $game->attendees->min('id');

            app(StoreGameScores::class)->execute($game, $game->attendees->mapWithKeys(
                fn (EventAttendee $attendee): array => [$attendee->id => [$victoryPoints->id => $attendee->id === $winnerId ? 100 : $attendee->id % 50]],
            )->all());
        });

    return $round;
}

/**
 * Each Attendee's position, by id.
 *
 * @return array<int, int>
 */
function knockoutPositions(Event $event): array
{
    return collect(test()->getJson(route('events.standings.index', ['event' => $event->slug]))->assertSuccessful()->json('data'))
        ->mapWithKeys(fn (array $row): array => [$row['attendee']['id'] => $row['position']])
        ->all();
}

/**
 * The Attendees who lost a Game in this Round.
 *
 * @return list<int>
 */
function losersOf(Round $round): array
{
    return $round->games()->where('is_bye', false)->with('attendees')->get()
        ->map(fn (Game $game): int => $game->attendees->max('id'))
        ->sort()->values()->all();
}

test('a finished knockout ranks the winner first, the final\'s loser second, and each earlier round\'s losers together below', function () {
    $event = knockoutWithStandings(8);

    $roundOne = playNextKnockoutRound($event);
    $roundTwo = playNextKnockoutRound($event);
    $final = playNextKnockoutRound($event);

    $finalGame = $final->games()->with('attendees')->sole();
    $positions = knockoutPositions($event);

    expect($positions[$finalGame->attendees->min('id')])->toBe(1)
        ->and($positions[$finalGame->attendees->max('id')])->toBe(2);

    foreach (losersOf($roundTwo) as $id) {
        expect($positions[$id])->toBe(3);
    }

    foreach (losersOf($roundOne) as $id) {
        expect($positions[$id])->toBe(5);
    }
});

test('mid-event, everyone still in shares the top above every eliminated attendee', function () {
    $event = knockoutWithStandings(8);
    $roundOne = playNextKnockoutRound($event);

    $positions = knockoutPositions($event);
    $losers = losersOf($roundOne);

    foreach ($positions as $id => $position) {
        expect($position)->toBe(in_array($id, $losers, true) ? 5 : 1);
    }
});

test('a dropped attendee ranks with those eliminated in the round they would next have played', function () {
    $event = knockoutWithStandings(8);
    $roundOne = playNextKnockoutRound($event);
    $dropped = $roundOne->games()->with('attendees')->first()->attendees->min('id');

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));
    $roundTwo = playNextKnockoutRound($event);

    $positions = knockoutPositions($event);

    foreach (losersOf($roundTwo) as $id) {
        expect($positions[$id])->toBe($positions[$dropped]);
    }
    expect($positions[$dropped])->toBe(3);
});

test('a knockout still shows each attendee\'s totals, and says the round they went out in', function () {
    $event = knockoutWithStandings(4);
    $roundOne = playNextKnockoutRound($event);
    [$knockedOut] = losersOf($roundOne);

    $row = collect($this->getJson(route('events.standings.index', ['event' => $event->slug]))->json('data'))
        ->firstWhere('attendee.id', $knockedOut);

    expect(collect($row['scores'])->keyBy('score_type.slug')['victory-points']['value'])->toBe(number_format($knockedOut % 50, 2, '.', ''))
        ->and($row['eliminated_in_round'])->toBe(1);
});

test('an attendee still in has no round they went out in', function () {
    $event = knockoutWithStandings(4);
    playNextKnockoutRound($event);

    $rows = collect($this->getJson(route('events.standings.index', ['event' => $event->slug]))->json('data'));

    expect($rows->where('position', 1)->pluck('eliminated_in_round')->unique()->all())->toBe([null]);
});

test('naming who goes through from a level game moves the standings stamp, since it moves the standings', function () {
    $event = knockoutWithStandings(4);
    $round = playNextKnockoutRound($event);

    $before = $this->getJson(route('events.pulse', $event))->json('data.standings');

    $this->travel(1)->second();
    $game = $round->games()->with('attendees')->first();
    $game->forceFill(['advancing_attendee_id' => $game->attendees[0]->id])->save();

    expect($this->getJson(route('events.pulse', $event))->json('data.standings'))->not->toBe($before);
});

test('outside a knockout no attendee has a round they went out in, and the ranking is by totals', function () {
    $event = pairableEvent(['standings_visible' => true]);
    [$winner, $loser] = EventAttendee::factory()->count(2)->for($event)->withMember()->create()->all();
    $round = generatePairings($event);
    $round->update(['status' => RoundStatus::Live]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();
    app(StoreGameScores::class)->execute($round->games()->sole(), [
        $winner->id => [$victoryPoints->id => 20],
        $loser->id => [$victoryPoints->id => 10],
    ]);
    app(DropAttendee::class)->execute($winner);

    $rows = collect($this->getJson(route('events.standings.index', ['event' => $event->slug]))->json('data'));

    expect($rows->pluck('eliminated_in_round')->unique()->all())->toBe([null])
        ->and($rows->firstWhere('attendee.id', $winner->id)['position'])->toBe(1);
});

test('a team that drops late was still in at the round the movement is measured from', function () {
    $event = knockoutWithStandings(8);
    playNextKnockoutRound($event);
    $roundTwo = playNextKnockoutRound($event);
    $lateDropper = $roundTwo->games()->with('attendees')->first()->attendees->min('id');

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($lateDropper));

    $row = collect($this->getJson(route('events.standings.index', ['event' => $event->slug]))->json('data'))
        ->firstWhere('attendee.id', $lateDropper);

    // Still in, sharing 1st, after Round 1; out in Round 3 now, 2nd behind
    // the one Round 2 winner left in.
    expect($row['eliminated_in_round'])->toBe(3)
        ->and($row['position'])->toBe(2)
        ->and($row['movement'])->toBe(-1);
});

test('a draft round already pairing a team that drops does not count as played', function () {
    $event = knockoutWithStandings(8);
    $roundOne = playNextKnockoutRound($event);
    $roundTwo = generatePairings($event);
    $dropper = $roundTwo->games()->where('is_bye', false)->with('attendees')->first()->attendees->min('id');

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropper));

    $row = collect($this->getJson(route('events.standings.index', ['event' => $event->slug]))->json('data'))
        ->firstWhere('attendee.id', $dropper);

    expect($row['eliminated_in_round'])->toBe(2);
});

test('dropping a team moves the standings stamp, since it moves the standings', function () {
    $event = knockoutWithStandings(4);
    $round = playNextKnockoutRound($event);
    $before = $this->getJson(route('events.pulse', $event))->json('data.standings');

    $this->travel(1)->second();
    app(DropAttendee::class)->execute(EventAttendee::findOrFail($round->games()->with('attendees')->first()->attendees->min('id')));

    expect($this->getJson(route('events.pulse', $event))->json('data.standings'))->not->toBe($before);
});

test('standings stay a handful of queries, however many rounds a knockout has run', function () {
    $event = knockoutWithStandings(8);
    playNextKnockoutRound($event);
    playNextKnockoutRound($event);

    $count = function () use ($event): int {
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (! str_contains($query->sql, '`cache`')) {
                $queries++;
            }
        });
        $this->getJson(route('events.standings.index', ['event' => $event->slug]))->assertSuccessful();

        return $queries;
    };

    $twoRounds = $count();
    playNextKnockoutRound($event);

    expect($count() - $twoRounds)->toBeLessThanOrEqual(0);
});
