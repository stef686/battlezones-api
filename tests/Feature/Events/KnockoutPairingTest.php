<?php

use App\Actions\Events\GenerateRoundPairings;
use App\Actions\Events\StoreGameScores;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotGeneratePairings;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;

/**
 * A Knockout Event ranked on Match Points, then Victory Points.
 */
function knockoutEvent(int $fieldSize): Event
{
    $event = pairableEvent();
    $event->update(['pairing_format' => PairingFormat::Knockout]);

    EventAttendee::factory()->count($fieldSize)->for($event)->withMember()->create();

    return $event;
}

/**
 * @return array{games: int, byes: int}
 */
function gamesAndByes(Round $round): array
{
    return [
        'games' => $round->games()->where('is_bye', false)->count(),
        'byes' => $round->games()->where('is_bye', true)->count(),
    ];
}

test('round 1 gives just enough byes that round 2 is a power of two, and everyone plays or sits out once', function (int $fieldSize, int $games, int $byes) {
    $event = knockoutEvent($fieldSize);

    $round = generatePairings($event);

    $placed = $round->games()->with('attendees')->get()->flatMap->attendees->pluck('id');

    expect(gamesAndByes($round))->toBe(['games' => $games, 'byes' => $byes])
        ->and($placed->sort()->values()->all())->toBe($event->attendees()->orderBy('id')->pluck('id')->all());
})->with([
    'a power of two' => [8, 4, 0],
    'twelve' => [12, 4, 4],
    'three' => [3, 1, 1],
    'five' => [5, 1, 3],
    'two' => [2, 1, 0],
]);

/**
 * Publish a Round and settle every Game in it on Victory Points, the lower
 * id winning unless $winner says otherwise.
 *
 * @param  (Closure(Game): int)|null  $winner  the id of the Attendee to win each Game
 */
function playKnockoutRound(Round $round, ?Closure $winner = null): void
{
    $round->update(['status' => RoundStatus::Live]);
    $victoryPoints = $round->event->scoreTypes()->where('slug', 'victory-points')->sole();

    $round->games()->where('is_bye', false)->with('attendees')->get()
        ->each(function (Game $game) use ($victoryPoints, $winner): void {
            $winnerId = $winner !== null ? $winner($game) : $game->attendees->min('id');

            app(StoreGameScores::class)->execute(
                $game,
                $game->attendees->mapWithKeys(fn (EventAttendee $attendee): array => [
                    $attendee->id => [$victoryPoints->id => $attendee->id === $winnerId ? 20 : 10],
                ])->all(),
            );
        });
}

/**
 * Who goes through from each slot of a played Round, in bracket order.
 *
 * @return list<int>
 */
function advancingFrom(Round $round): array
{
    return $round->games()->with('attendees')->orderBy('bracket_slot')->get()
        ->map(fn (Game $game): int => $game->is_bye ? $game->attendees->sole()->id : $game->attendees->min('id'))
        ->all();
}

/**
 * The Games of a Round in bracket order, each pair sorted.
 *
 * @return list<list<int>>
 */
function bracketOf(Round $round): array
{
    return $round->games()->with('attendees')->orderBy('bracket_slot')->get()
        ->map(fn (Game $game): array => $game->attendees->pluck('id')->sort()->values()->all())
        ->all();
}

test('each later round pairs the winners of neighbouring games, until one attendee remains', function () {
    $event = knockoutEvent(8);

    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [$a, $b, $c, $d] = advancingFrom($roundOne);

    $roundTwo = generatePairings($event);
    expect(bracketOf($roundTwo))->toBe([[min($a, $b), max($a, $b)], [min($c, $d), max($c, $d)]]);
    playKnockoutRound($roundTwo);
    [$e, $f] = advancingFrom($roundTwo);

    $final = generatePairings($event);
    expect(bracketOf($final))->toBe([[min($e, $f), max($e, $f)]]);
    playKnockoutRound($final);

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'The knockout has a winner.');
    expect($event->rounds()->count())->toBe(3);
});

test('round 1 byes carry their holders into round 2, where they meet round 1 winners', function () {
    $event = knockoutEvent(12);

    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    $byeHolders = $roundOne->games()->where('is_bye', true)->with('attendees')->get()->flatMap->attendees->pluck('id');

    $roundTwo = generatePairings($event);

    expect(gamesAndByes($roundTwo))->toBe(['games' => 4, 'byes' => 0]);
    foreach (bracketOf($roundTwo) as $pair) {
        expect(collect($pair)->intersect($byeHolders))->toHaveCount(1);
    }
});

test('pairing a later round again re-derives the same games', function () {
    $event = knockoutEvent(8);
    playKnockoutRound(generatePairings($event));

    $round = generatePairings($event);
    $before = bracketOf($round);

    expect(bracketOf(app(GenerateRoundPairings::class)->regenerate($round)))->toBe($before);
});

test('an eliminated attendee is never paired again', function () {
    $event = knockoutEvent(6);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);

    $losers = $roundOne->games()->where('is_bye', false)->with('attendees')->get()
        ->map(fn (Game $game): int => $game->attendees->max('id'));

    $later = collect([generatePairings($event)])->flatMap(fn (Round $round): array => array_merge(...bracketOf($round)));

    expect($later->intersect($losers))->toBeEmpty();
});

test('a game level on every ranked score blocks the next round, saying which', function () {
    $event = knockoutEvent(4);
    $roundOne = generatePairings($event);
    $roundOne->update(['status' => RoundStatus::Live]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    [$decided, $level] = $roundOne->games()->with('attendees')->orderBy('table_number')->get()->all();
    app(StoreGameScores::class)->execute($decided, [
        $decided->attendees[0]->id => [$victoryPoints->id => 20],
        $decided->attendees[1]->id => [$victoryPoints->id => 10],
    ]);
    app(StoreGameScores::class)->execute($level, $level->attendees->mapWithKeys(
        fn (EventAttendee $attendee): array => [$attendee->id => [$victoryPoints->id => 15]],
    )->all());

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, "The game on table {$level->table_number} is level on every ranked score");
    expect($event->rounds()->count())->toBe(1);
});

test('a game is won on the first ranked score that separates the two, even against a later one', function () {
    $event = knockoutEvent(4);
    $roundOne = generatePairings($event);
    $roundOne->update(['status' => RoundStatus::Live]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    // Match Points are derived from Victory Points, so both rank one way: the
    // tiebreaker can only decide a Game the leading Score Type leaves level.
    $event->scoreTypes()->where('slug', 'match-points')->update(['ranking_order' => null]);
    $event->scoreTypes()->where('slug', 'victory-points')->update(['sort_direction' => 'asc']);

    $roundOne->games()->with('attendees')->get()->each(fn (Game $game) => app(StoreGameScores::class)->execute($game, [
        $game->attendees->min('id') => [$victoryPoints->id => 5],
        $game->attendees->max('id') => [$victoryPoints->id => 25],
    ]));

    $winners = collect(bracketOf(generatePairings($event->fresh())))->flatten()->sort()->values();

    expect($winners->all())->toBe(collect(pairingsOf($roundOne))->map(fn (array $pair): int => $pair[0])->sort()->values()->all());
});

test('an attendee who enters while round 1 is a draft is taken in when it is paired again', function () {
    $event = knockoutEvent(4);
    $round = generatePairings($event);

    $newcomer = EventAttendee::factory()->for($event)->withMember()->create();

    $again = app(GenerateRoundPairings::class)->regenerate($round);

    expect(collect(bracketOf($again))->flatten())->toContain($newcomer->id)
        ->and(gamesAndByes($again))->toBe(['games' => 1, 'byes' => 3]);
});

test('round 1 cannot be published while it leaves out an attendee who entered after it was paired', function () {
    $event = knockoutEvent(4);
    $round = generatePairings($event);
    $organiser = organiserOf($event);

    EventAttendee::factory()->for($event)->withMember()->create();

    $this->actingAs($organiser)
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $round->id]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The field has changed since Round 1 was paired. Pair it again before publishing.');
});

test('a knockout says how many rounds its field needs, from round 1 once it is paired', function () {
    $event = knockoutEvent(12);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', 4);

    generatePairings($event)->update(['status' => RoundStatus::Live]);
    EventAttendee::query()->where('event_id', $event->id)->limit(5)->update(['dropped_at' => now()]);

    $this->actingAs($organiser)
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', 4);
});

test('a knockout of one entrant or none has no round count yet', function () {
    $event = knockoutEvent(1);

    $this->actingAs(organiserOf($event))
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', null);
});
