<?php

use App\Actions\Events\DropAttendee;
use App\Actions\Events\GenerateRoundPairings;
use App\Actions\Events\StoreGameScores;
use App\Actions\Events\UndropAttendee;
use App\Enums\Allegiance;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotGeneratePairings;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;
use App\Services\RoundRobinSchedule;

/**
 * A Round Robin Event ranked on Match Points, then Victory Points.
 *
 * @param  array<string, mixed>  $settings
 */
function roundRobinEvent(int $fieldSize, array $settings = []): Event
{
    $event = pairableEvent($settings);
    $event->update(['pairing_format' => PairingFormat::RoundRobin]);

    EventAttendee::factory()->count($fieldSize)->for($event)->withMember()->create();

    return $event;
}

/**
 * Publish a Round and draw every Game in it, so the next can be paired.
 */
function playOut(Round $round): void
{
    $round->update(['status' => RoundStatus::Live]);
    $victoryPoints = $round->event->scoreTypes()->where('slug', 'victory-points')->sole();

    $round->games()->where('is_bye', false)->with('attendees')->get()
        ->each(fn (Game $game) => app(StoreGameScores::class)->execute(
            $game,
            $game->attendees->mapWithKeys(fn (EventAttendee $attendee): array => [
                $attendee->id => [$victoryPoints->id => 15],
            ])->all(),
        ));
}

/**
 * Pair and play every Round of the schedule, returning each Round's Games.
 *
 * @return list<Round>
 */
function playSchedule(Event $event, int $rounds): array
{
    $played = [];

    for ($number = 1; $number <= $rounds; $number++) {
        $round = generatePairings($event);
        playOut($round);
        $played[] = $round;
    }

    return $played;
}

test('in an even field every attendee meets every other exactly once', function () {
    $event = roundRobinEvent(6);

    $meetings = collect(playSchedule($event, 5))
        ->flatMap(fn (Round $round): array => pairingsOf($round))
        ->map(fn (array $pair): string => implode('-', $pair));

    expect($meetings)->toHaveCount(15)
        ->and($meetings->unique())->toHaveCount(15);
});

test('in an odd field every attendee meets every other once and sits out exactly one round', function () {
    $event = roundRobinEvent(5);

    $rounds = playSchedule($event, 5);

    $meetings = collect($rounds)
        ->flatMap(fn (Round $round): array => $round->games()->where('is_bye', false)->get()->map(
            fn (Game $game): string => $game->attendees()->orderBy('event_attendees.id')->pluck('event_attendees.id')->implode('-'),
        )->all());

    $byes = collect($rounds)->map(
        fn (Round $round): array => $round->games()->where('is_bye', true)->with('attendees')->get()
            ->flatMap(fn (Game $game) => $game->attendees->pluck('id'))->all(),
    );

    expect($meetings)->toHaveCount(10)
        ->and($meetings->unique())->toHaveCount(10)
        ->and($byes->every(fn (array $sittingOut): bool => count($sittingOut) === 1))->toBeTrue()
        ->and($byes->flatten()->unique()->sort()->values()->all())
        ->toBe($event->attendees()->orderBy('id')->pluck('id')->all());
});

test('pairing a round again re-derives the same games', function () {
    $event = roundRobinEvent(6);
    playSchedule($event, 1);

    $round = generatePairings($event);
    $before = pairingsOf($round);

    $again = app(GenerateRoundPairings::class)->regenerate($round);

    expect(pairingsOf($again))->toBe($before);
});

test('pairing ignores the standings', function () {
    $event = roundRobinEvent(4);
    $first = generatePairings($event);
    playOut($first);

    // The same field always yields the same schedule, so Round 2 is what a
    // fresh field of the same entrants would be given whoever won Round 1.
    $round = generatePairings($event);
    [$a, $b, $c, $d] = $event->attendees()->orderBy('id')->pluck('id')->all();

    expect(pairingsOf($first))->toBe([[$a, $d], [$b, $c]])
        ->and(pairingsOf($round))->toBe([[$a, $c], [$b, $d]]);
});

test('with no round count, generating past the end of the schedule is refused', function () {
    $event = roundRobinEvent(4);
    playSchedule($event, 3);

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'Every Attendee has met every other.');

    expect($event->rounds()->count())->toBe(3);
});

test('a round count above the schedule starts it again, stopping part way through the later pass', function () {
    $event = roundRobinEvent(4, ['round_count' => 5]);

    [$roundOne, $roundTwo, , $roundFour, $roundFive] = playSchedule($event, 5);

    expect(pairingsOf($roundFour))->toBe(pairingsOf($roundOne))
        ->and(pairingsOf($roundFive))->toBe(pairingsOf($roundTwo));

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'scheduled for 5 rounds');
});

test('a smaller round count stops part way through the schedule', function () {
    $event = roundRobinEvent(6, ['round_count' => 2]);
    playSchedule($event, 2);

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'scheduled for 2 rounds');
});

test('an attendee who enters while round 1 is a draft is taken in when it is paired again', function () {
    $event = roundRobinEvent(4);
    $round = generatePairings($event);

    $newcomer = EventAttendee::factory()->for($event)->withMember()->create();

    $again = app(GenerateRoundPairings::class)->regenerate($round);

    expect($again->games()->whereHas('attendees', fn ($query) => $query->whereKey($newcomer->id))->exists())->toBeTrue();
});

test('round 1 cannot be published while it leaves out an attendee who entered after it was paired', function () {
    $event = roundRobinEvent(4);
    $round = generatePairings($event);
    $organiser = organiserOf($event);

    EventAttendee::factory()->for($event)->withMember()->create();

    $this->actingAs($organiser)
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $round->id]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The field has changed since Round 1 was paired. Pair it again before publishing.');

    expect($round->refresh()->status)->toBe(RoundStatus::Draft);

    $again = app(GenerateRoundPairings::class)->regenerate($round);

    $this->actingAs($organiser)
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $again->id]))
        ->assertSuccessful();
});

test('an attendee completes a round robin left without a round count once the whole schedule is played', function () {
    $event = roundRobinEvent(4);
    $attendee = $event->attendees()->firstOrFail();

    playSchedule($event, 2);

    expect($event->hasCompletedEveryRound($attendee))->toBeFalse();

    playSchedule($event, 1);

    expect($event->hasCompletedEveryRound($attendee))->toBeTrue();
});

test('later rounds follow the round 1 field', function () {
    $event = roundRobinEvent(4);
    playSchedule($event, 1);

    // Entries are closed by now; one slipped in by the back door is not in
    // the schedule Round 1 fixed.
    $straggler = EventAttendee::factory()->for($event)->withMember()->create();

    $round = generatePairings($event);

    expect($round->games()->count())->toBe(2)
        ->and(collect(pairingsOf($round))->flatten())->not->toContain($straggler->id);
});

test('the event says how many rounds it will run', function (?int $roundCount, int $fieldSize, ?int $expectedBefore, int $expectedAfter) {
    $event = roundRobinEvent($fieldSize, ['round_count' => $roundCount]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', $expectedBefore);

    generatePairings($event);

    $this->actingAs($organiser)
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', $expectedAfter);
})->with([
    'the whole schedule of an even field' => [null, 6, null, 5],
    'the whole schedule of an odd field' => [null, 5, null, 5],
    'a smaller round count' => [3, 6, 3, 3],
    'a round count past the schedule' => [8, 6, 8, 8],
]);

test('a swiss event says the round count it was given', function () {
    $event = pairableEvent(['round_count' => 4]);

    $this->actingAs(organiserOf($event))
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.round_count', 4);
});

/**
 * The Attendee ids the schedule meets in Round $number, each pair sorted,
 * from the whole field in id order: what that Round would be with no Drops.
 *
 * @return list<array{int, int}>
 */
function scheduledPairs(Event $event, int $number): array
{
    $schedule = new RoundRobinSchedule($event->attendees()->orderBy('id')->pluck('id')->all());

    return array_map(function (array $pair): array {
        sort($pair);

        return $pair;
    }, $schedule->round($number)['pairs']);
}

/**
 * The Attendee ids given a Bye in this Round.
 *
 * @return list<int>
 */
function byesIn(Round $round): array
{
    return $round->games()->where('is_bye', true)->with('attendees')->get()
        ->map(fn (Game $game): int => $game->attendees->sole()->id)
        ->sort()->values()->all();
}

test('a dropped attendee\'s scheduled opponent gets a bye, its match points awarded', function () {
    $event = roundRobinEvent(4);
    playSchedule($event, 1);

    [$dropped, $stranded] = scheduledPairs($event, 2)[0];
    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));

    $round = generatePairings($event);

    expect(byesIn($round))->toBe([$stranded])
        ->and(collect(pairingsOf($round))->flatten())->not->toContain($dropped)
        ->and(pairingsOf($round))->toContain(scheduledPairs($event, 2)[1]);

    $bye = $round->games()->where('is_bye', true)->sole();
    $matchPoints = $event->scoreTypes()->where('slug', 'match-points')->sole();

    expect($bye->scores()->where('event_score_type_id', $matchPoints->id)->value('value'))->toEqual(3);
});

test('a drop leaves the games already played and their scores as they were', function () {
    $event = roundRobinEvent(4);
    [$roundOne] = playSchedule($event, 1);

    $dropped = scheduledPairs($event, 2)[0][0];
    $before = $roundOne->games()->with('scores')->get()->toArray();

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));
    generatePairings($event);

    expect($roundOne->games()->with('scores')->get()->toArray())->toBe($before);
});

test('in an odd field a round holds the scheduled bye and one for each stranded opponent', function () {
    $event = roundRobinEvent(5);
    playSchedule($event, 1);

    $schedule = new RoundRobinSchedule($event->attendees()->orderBy('id')->pluck('id')->all());
    ['pairs' => [[$dropped, $stranded]], 'byes' => [$sittingOut]] = $schedule->round(2);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));

    $round = generatePairings($event);

    expect(byesIn($round))->toBe(collect([$stranded, $sittingOut])->sort()->values()->all())
        ->and($round->games()->where('is_bye', false)->count())->toBe(1);
});

test('a bye the schedule gave a dropped attendee goes to nobody', function () {
    $event = roundRobinEvent(5);
    playSchedule($event, 1);

    $schedule = new RoundRobinSchedule($event->attendees()->orderBy('id')->pluck('id')->all());
    ['byes' => [$sittingOut]] = $schedule->round(2);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($sittingOut));

    $round = generatePairings($event);

    expect(byesIn($round))->toBe([])
        ->and(pairingsOf($round))->toBe(scheduledPairs($event, 2));
});

test('an attendee whose drop is reversed meets its scheduled opponents again from the next round', function () {
    $event = roundRobinEvent(4);
    playSchedule($event, 1);

    $dropped = EventAttendee::findOrFail(scheduledPairs($event, 2)[0][0]);
    app(DropAttendee::class)->execute($dropped);
    playOut(generatePairings($event));

    app(UndropAttendee::class)->execute($dropped);

    $round = generatePairings($event);

    expect(byesIn($round))->toBe([])
        ->and(pairingsOf($round))->toBe(scheduledPairs($event, 3));
});

test('pairing a draft round again follows a drop and its reversal made since it was drafted', function () {
    $event = roundRobinEvent(4);
    playSchedule($event, 1);
    $draft = generatePairings($event);

    [$droppedId, $stranded] = scheduledPairs($event, 2)[0];
    $dropped = EventAttendee::findOrFail($droppedId);

    app(DropAttendee::class)->execute($dropped);
    $draft = app(GenerateRoundPairings::class)->regenerate($draft);

    expect(byesIn($draft))->toBe([$stranded]);

    app(UndropAttendee::class)->execute($dropped);
    $draft = app(GenerateRoundPairings::class)->regenerate($draft);

    expect(byesIn($draft))->toBe([])
        ->and(pairingsOf($draft))->toBe(scheduledPairs($event, 2));
});

test('a round is not paired once fewer than two attendees are left standing', function (int $dropping) {
    $event = roundRobinEvent(4);
    playSchedule($event, 1);

    $event->attendees()->orderBy('id')->take($dropping)->get()
        ->each(fn (EventAttendee $attendee) => app(DropAttendee::class)->execute($attendee));

    expect(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, 'too few Attendees');
    expect($event->rounds()->count())->toBe(1);
})->with(['one left' => 3, 'nobody left' => 4]);

test('meeting again in a later pass of the schedule is not flagged as a rematch', function () {
    $event = roundRobinEvent(4, ['round_count' => 4]);
    playSchedule($event, 3);
    $round = generatePairings($event);

    $games = $this->actingAs(organiserOf($event))
        ->getJson(route('events.rounds.show', ['event' => $event->slug, 'round' => $round->id]))
        ->assertSuccessful()
        ->json('data.games');

    expect($games)->toHaveCount(2)
        ->and(array_column($games, 'is_rematch'))->toBe([false, false]);
});

/**
 * A Round Robin opposing Allegiances: $loyalists against $traitors.
 *
 * @param  array<string, mixed>  $settings
 * @return array{Event, list<int>, list<int>} the Event, then each side's ids
 */
function opposedRoundRobin(int $loyalists, int $traitors, array $settings = []): array
{
    $event = pairableEvent(['requires_opposed_allegiance' => true, ...$settings]);
    $event->update(['pairing_format' => PairingFormat::RoundRobin]);

    $side = fn (int $count, Allegiance $allegiance): array => EventAttendee::factory()
        ->count($count)->for($event)->withMember()->create(['allegiance' => $allegiance])
        ->pluck('id')->all();

    return [$event, $side($loyalists, Allegiance::Loyalist), $side($traitors, Allegiance::Traitor)];
}

/**
 * Every Game played across these Rounds, as "loyalist-traitor" ids, failing
 * the test should any Game sit two Attendees of one Allegiance together.
 *
 * @param  list<Round>  $rounds
 * @param  list<int>  $loyalists
 * @return list<string>
 */
function opposedMeetings(array $rounds, array $loyalists): array
{
    return collect($rounds)
        ->flatMap(fn (Round $round): array => pairingsOf($round))
        ->filter(fn (array $pair): bool => count($pair) === 2)
        ->map(function (array $pair) use ($loyalists): string {
            $loyal = array_values(array_filter($pair, fn (int $id): bool => in_array($id, $loyalists, true)));

            expect($loyal)->toHaveCount(1);

            return $loyal[0].'-'.array_values(array_diff($pair, $loyal))[0];
        })
        ->values()
        ->all();
}

test('an opposed round robin meets every loyalist with every traitor exactly once, never their own side', function () {
    [$event, $loyalists, $traitors] = opposedRoundRobin(3, 3);

    $rounds = playSchedule($event, 3);
    $meetings = opposedMeetings($rounds, $loyalists);

    expect($meetings)->toHaveCount(9)
        ->and(array_unique($meetings))->toHaveCount(9)
        ->and(collect($rounds)->flatMap(fn (Round $round): array => byesIn($round))->all())->toBe([])
        ->and(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, 'Every Loyalist has met every Traitor.');
});

test('an uneven opposed round robin runs as long as the larger side, its surplus on byes each round', function () {
    [$event, $loyalists, $traitors] = opposedRoundRobin(5, 3);

    $rounds = playSchedule($event, 5);
    $meetings = opposedMeetings($rounds, $loyalists);
    $byes = collect($rounds)->map(fn (Round $round): array => byesIn($round));

    expect($meetings)->toHaveCount(15)
        ->and(array_unique($meetings))->toHaveCount(15)
        ->and(collect($rounds)->every(fn (Round $round): bool => $round->games()->where('is_bye', false)->count() === 3))->toBeTrue()
        ->and($byes->every(fn (array $sittingOut): bool => count($sittingOut) === 2))->toBeTrue()
        ->and($byes->flatten()->diff($loyalists)->all())->toBe([])
        ->and($byes->flatten()->countBy()->values()->unique()->all())->toBe([2])
        ->and(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, 'Every Loyalist has met every Traitor.');
});

test('an opposed round robin says it runs as many rounds as its larger side', function () {
    [$event] = opposedRoundRobin(5, 3);

    expect($event->plannedRoundCount())->toBeNull();

    generatePairings($event);

    expect($event->refresh()->plannedRoundCount())->toBe(5);
});

test('an opposed round robin past its schedule meets the same opposed pairs again', function () {
    [$event, $loyalists] = opposedRoundRobin(3, 2, ['round_count' => 4]);

    $rounds = playSchedule($event, 4);

    expect(pairingsOf($rounds[3]))->toBe(pairingsOf($rounds[0]))
        ->and(byesIn($rounds[3]))->toBe(byesIn($rounds[0]));

    opposedMeetings($rounds, $loyalists);
});

test('an opposed round robin refuses a field missing an allegiance, or all on one side', function (Closure $field, string $reason) {
    $event = pairableEvent(['requires_opposed_allegiance' => true]);
    $event->update(['pairing_format' => PairingFormat::RoundRobin]);
    $field($event);

    expect(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, $reason);
})->with([
    'an attendee without an allegiance' => [function (Event $event): void {
        EventAttendee::factory()->count(2)->for($event)->withMember()->create(['allegiance' => Allegiance::Loyalist]);
        EventAttendee::factory()->for($event)->withMember()->create(['allegiance' => Allegiance::Traitor]);
        EventAttendee::factory()->for($event)->withMember()->create(['allegiance' => null]);
    }, 'have no Allegiance'],
    'one allegiance only' => [function (Event $event): void {
        EventAttendee::factory()->count(4)->for($event)->withMember()->create(['allegiance' => Allegiance::Loyalist]);
    }, 'shares one Allegiance'],
]);

test('a dropped attendee in an opposed round robin strands their scheduled opponent on a bye', function () {
    [$event, $loyalists, $traitors] = opposedRoundRobin(2, 2);
    playSchedule($event, 1);

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($traitors[0]));

    $round = generatePairings($event);

    expect(byesIn($round))->toHaveCount(1)
        ->and($loyalists)->toContain(byesIn($round)[0])
        ->and(collect(pairingsOf($round))->flatten())->not->toContain($traitors[0])
        ->and(opposedMeetings([$round], $loyalists))->toHaveCount(1);
});

test('an opposed round robin stops pairing once every attendee left standing is on one side', function () {
    [$event, , $traitors] = opposedRoundRobin(2, 2);
    playSchedule($event, 1);

    foreach ($traitors as $traitor) {
        app(DropAttendee::class)->execute(EventAttendee::findOrFail($traitor));
    }

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, 'Every Attendee shares one Allegiance');
});

test('round 1 of an opposed round robin cannot be published once an allegiance has changed under it', function (Closure $switch) {
    [$event, $loyalists, $traitors] = opposedRoundRobin(3, 2);
    $round = generatePairings($event);
    $organiser = organiserOf($event);

    $switch($round, $loyalists, $traitors);

    $this->actingAs($organiser)
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $round->id]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'An Allegiance has changed since this round was paired. Pair it again before publishing.');

    expect($round->refresh()->status)->toBe(RoundStatus::Draft);

    $again = app(GenerateRoundPairings::class)->regenerate($round);

    $this->actingAs($organiser)
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $again->id]))
        ->assertSuccessful();
})->with([
    'a traitor in a game turns loyalist, sitting one side against itself' => [function (Round $round, array $loyalists, array $traitors): void {
        EventAttendee::findOrFail($traitors[0])->update(['allegiance' => Allegiance::Loyalist]);
    }],
    'the loyalist on a bye turns traitor, so the sides no longer give this round' => [function (Round $round): void {
        EventAttendee::findOrFail(byesIn($round)[0])->update(['allegiance' => Allegiance::Traitor]);
    }],
]);

test('no round of an opposed event is published with a game one side plays against itself', function () {
    $event = pairableEvent(['requires_opposed_allegiance' => true]);
    [$loyalist] = EventAttendee::factory()->count(2)->for($event)->withMember()->create(['allegiance' => Allegiance::Loyalist])->all();
    EventAttendee::factory()->count(2)->for($event)->withMember()->create(['allegiance' => Allegiance::Traitor]);
    $round = generatePairings($event);

    $opponent = $round->games()->whereHas('attendees', fn ($query) => $query->whereKey($loyalist->id))->sole()
        ->attendees()->whereKeyNot($loyalist->id)->sole();
    $opponent->update(['allegiance' => Allegiance::Loyalist]);

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.rounds.publish', ['event' => $event->slug, 'round' => $round->id]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'An Allegiance has changed since this round was paired. Pair it again before publishing.');
});
