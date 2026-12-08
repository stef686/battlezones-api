<?php

use App\Actions\Events\DropAttendee;
use App\Actions\Events\GenerateRoundPairings;
use App\Actions\Events\StoreGameScores;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotGeneratePairings;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventPoll;
use App\Models\Game;
use App\Models\Round;
use Illuminate\Testing\TestResponse;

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

test('an attendee whose due opponent has dropped gets a bye in their place', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [$a, $b, $c, $d] = advancingFrom($roundOne);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($b));

    $roundTwo = generatePairings($event);

    expect(bracketOf($roundTwo))->toBe([[$a], [min($c, $d), max($c, $d)]])
        ->and(gamesAndByes($roundTwo))->toBe(['games' => 1, 'byes' => 1]);
});

test('a slot emptied by two drops passes a bye on to the attendee due to meet its winner', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [$a, $b, $c, $d] = advancingFrom($roundOne);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($a));
    app(DropAttendee::class)->execute(EventAttendee::findOrFail($b));

    $roundTwo = generatePairings($event);
    expect(bracketOf($roundTwo))->toBe([[min($c, $d), max($c, $d)]]);
    playKnockoutRound($roundTwo);

    $final = generatePairings($event);

    expect(bracketOf($final))->toBe([[min($c, $d)]])
        ->and(gamesAndByes($final))->toBe(['games' => 0, 'byes' => 1]);
});

test('a knockout ranked on no score type says so, rather than calling every game level', function () {
    $event = knockoutEvent(4);
    playKnockoutRound(generatePairings($event));
    $event->scoreTypes()->update(['ranking_order' => null]);

    expect(fn () => generatePairings($event->fresh()))
        ->toThrow(CannotGeneratePairings::class, 'No score type ranks this event');
});

test('an attendee may vote for a favourite opponent once knocked out, and the finalists once the final is played', function () {
    $event = knockoutEvent(4);
    $poll = EventPoll::factory()->for($event)->favouriteOpponent()->create(['votes_per_player' => 1]);

    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [$knockedOut, $finalist] = $roundOne->games()->with('attendees')->orderBy('table_number')->first()->attendees
        ->sortByDesc('id')->values()->all();

    expect($event->hasCompletedEveryRound($knockedOut))->toBeTrue()
        ->and($event->hasCompletedEveryRound($finalist))->toBeFalse();

    expect($poll->isOpenFor($knockedOut->memberships()->sole()->user))->toBeTrue();

    playKnockoutRound(generatePairings($event));

    expect($event->hasCompletedEveryRound($finalist))->toBeTrue();
});

/**
 * A four-entrant Knockout with Round 1 played and submitted and Round 2
 * paired: one of Round 1's Games, its winner and its loser.
 *
 * @return array{0: Event, 1: Game, 2: EventAttendee, 3: EventAttendee}
 */
function knockoutWithRoundTwoPaired(): array
{
    $event = knockoutEvent(4);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    $roundOne->games()->update(['submitted_at' => now()]);
    generatePairings($event);

    $game = $roundOne->games()->with('attendees')->orderBy('table_number')->first();
    [$winner, $loser] = $game->attendees->sortBy('id')->values()->all();

    return [$event, $game, $winner, $loser];
}

/**
 * Correct a Game so that $winner takes it 20–10, as an Organiser.
 */
function correctKnockoutGame(Event $event, Game $game, EventAttendee $winner, EventAttendee $loser, int $winnerScore = 20, int $loserScore = 10): TestResponse
{
    return test()->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
        'scores' => [
            $winner->id => ['victory-points' => $winnerScore],
            $loser->id => ['victory-points' => $loserScore],
        ],
    ]);
}

test('a correction that changes who went through while the next round is a draft pairs it again with the new winner', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $roundTwo = $event->rounds()->where('number', 2)->sole();

    $this->actingAs(organiserOf($event));
    correctKnockoutGame($event, $game, $loser, $winner)->assertSuccessful();

    $paired = collect(bracketOf($roundTwo))->flatten();

    expect($paired)->toContain($loser->id)
        ->and($paired)->not->toContain($winner->id)
        ->and($event->rounds()->count())->toBe(2);
});

test('a correction that changes who went through is refused once the next round is live, and accepted again after unpublishing it', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $roundTwo = $event->rounds()->where('number', 2)->sole();
    $roundTwo->update(['status' => RoundStatus::Live]);
    $this->actingAs(organiserOf($event));

    correctKnockoutGame($event, $game, $loser, $winner)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The next round is under way with the original winner.');

    expect(collect(bracketOf($roundTwo))->flatten())->toContain($winner->id);

    $this->deleteJson(route('events.rounds.unpublish', ['event' => $event->slug, 'round' => $roundTwo->id]))->assertSuccessful();

    correctKnockoutGame($event, $game, $loser, $winner)->assertSuccessful();
    expect(collect(bracketOf($roundTwo))->flatten())->toContain($loser->id);
});

test('a correction that changes who went through is refused for good once the next round has results', function (int $winnerScore, int $loserScore) {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $roundTwo = $event->rounds()->where('number', 2)->sole();
    playKnockoutRound($roundTwo);
    $this->actingAs(organiserOf($event));

    correctKnockoutGame($event, $game, $winner, $loser, $winnerScore, $loserScore)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The next round has results, so who went through can no longer change.');

    expect($game->scores()->where('event_attendee_id', $winner->id)->where('event_score_type_id', $event->scoreTypes()->where('slug', 'victory-points')->value('id'))->value('value'))->toEqual(20);
})->with([
    'the other side winning' => [10, 20],
    'a level game' => [15, 15],
]);

test('a correction that keeps the same winner is accepted whatever state the next round is in', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    playKnockoutRound($event->rounds()->where('number', 2)->sole());

    $this->actingAs(organiserOf($event))
        ->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $winner->id => ['victory-points' => 18],
                $loser->id => ['victory-points' => 11],
            ],
        ])
        ->assertSuccessful();
});

test('a drop reversed while the next round is a draft pairs it again, putting the attendee back', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [$a, $b] = advancingFrom($roundOne);

    $dropped = EventAttendee::findOrFail($b);
    app(DropAttendee::class)->execute($dropped);
    $roundTwo = generatePairings($event);
    expect(bracketOf($roundTwo)[0])->toBe([$a]);

    $this->actingAs(organiserOf($event))
        ->deleteJson(route('events.attendees.undrop', ['event' => $event->slug, 'attendee' => $b]))
        ->assertSuccessful();

    expect(bracketOf($roundTwo)[0])->toBe([min($a, $b), max($a, $b)])
        ->and($event->rounds()->count())->toBe(2);
});

test('a team that is not dropped is told so, whatever the next round', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [, $b] = advancingFrom($roundOne);
    generatePairings($event)->update(['status' => RoundStatus::Live]);

    $this->actingAs(organiserOf($event))
        ->deleteJson(route('events.attendees.undrop', ['event' => $event->slug, 'attendee' => $b]))
        ->assertJsonValidationErrors(['attendee' => 'This team has not been dropped.']);
});

test('a dropped team says whether undropping it pairs the drafted round again', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [, $wentThrough] = advancingFrom($roundOne);
    $knockedOut = $roundOne->games()->with('attendees')->first()->attendees->sortByDesc('id')->first();

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($wentThrough));
    app(DropAttendee::class)->execute($knockedOut);
    generatePairings($event);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->getJson(route('events.attendees.show', ['event' => $event->slug, 'attendee' => $wentThrough]))
        ->assertJsonPath('data.undrop_pairs_draft_round', true);

    $this->actingAs($organiser)
        ->getJson(route('events.attendees.show', ['event' => $event->slug, 'attendee' => $knockedOut->id]))
        ->assertJsonPath('data.undrop_pairs_draft_round', false);
});

test('a drop cannot be reversed once the next round is live, because the place has gone', function () {
    $event = knockoutEvent(8);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    [, $b] = advancingFrom($roundOne);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($b));
    generatePairings($event)->update(['status' => RoundStatus::Live]);

    $this->actingAs(organiserOf($event))
        ->deleteJson(route('events.attendees.undrop', ['event' => $event->slug, 'attendee' => $b]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['attendee' => 'Their place in the next round has gone to someone else.']);

    expect(EventAttendee::findOrFail($b)->isDropped())->toBeTrue();
});

test('a dropped attendee\'s unplayed game still blocks the next round until it has a result', function () {
    $event = knockoutEvent(4);
    $roundOne = generatePairings($event);
    $roundOne->update(['status' => RoundStatus::Live]);
    $game = $roundOne->games()->with('attendees')->orderBy('table_number')->first();

    app(DropAttendee::class)->execute($game->attendees[0]);

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'Round 1 still has results outstanding');
});

test('an attendee knocked out before dropping can still be undropped, having no place to lose', function () {
    $event = knockoutEvent(4);
    $roundOne = generatePairings($event);
    playKnockoutRound($roundOne);
    $knockedOut = $roundOne->games()->with('attendees')->first()->attendees->sortByDesc('id')->first();

    app(DropAttendee::class)->execute($knockedOut);
    generatePairings($event)->update(['status' => RoundStatus::Live]);

    $this->actingAs(organiserOf($event))
        ->deleteJson(route('events.attendees.undrop', ['event' => $event->slug, 'attendee' => $knockedOut->id]))
        ->assertSuccessful();
});

test('a correction that leaves a game level with the next round a draft asks for someone to be named first', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $roundTwo = $event->rounds()->where('number', 2)->sole();
    $this->actingAs(organiserOf($event));

    correctKnockoutGame($event, $game, $winner, $loser, 15, 15)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This result leaves the game level. Say who goes through with it.');

    expect(collect(bracketOf($roundTwo))->flatten())->toContain($winner->id);
});

test('a level correction that says who goes through is recorded, and a draft next round follows it', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $roundTwo = $event->rounds()->where('number', 2)->sole();
    $this->actingAs(organiserOf($event));

    $this->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
        'scores' => [
            $winner->id => ['victory-points' => 15],
            $loser->id => ['victory-points' => 15],
        ],
        'advancing_attendee_id' => $loser->id,
    ])->assertSuccessful()
        ->assertJsonPath('data.advancing.attendee_id', $loser->id);

    expect($game->fresh()->advancing_attendee_id)->toBe($loser->id)
        ->and(collect(bracketOf($roundTwo))->flatten())->toContain($loser->id)
        ->and(collect(bracketOf($roundTwo))->flatten())->not->toContain($winner->id);
});

test('who goes through is ignored on a correction its result decides', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $this->actingAs(organiserOf($event));

    $this->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
        'scores' => [
            $winner->id => ['victory-points' => 18],
            $loser->id => ['victory-points' => 11],
        ],
        'advancing_attendee_id' => $loser->id,
    ])->assertSuccessful();

    expect($game->fresh()->advancing_attendee_id)->toBeNull();
});

test('who goes through on a correction must be one of the two who played, and not dropped', function () {
    [$event, $game, $winner, $loser] = knockoutWithRoundTwoPaired();
    $stranger = EventAttendee::factory()->for($event)->withMember()->create();
    $loser->forceFill(['dropped_at' => now()])->save();
    $this->actingAs(organiserOf($event));

    foreach ([$stranger->id, $loser->id] as $named) {
        $this->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $winner->id => ['victory-points' => 15],
                $loser->id => ['victory-points' => 15],
            ],
            'advancing_attendee_id' => $named,
        ])->assertJsonValidationErrors(['advancing_attendee_id']);
    }
});
