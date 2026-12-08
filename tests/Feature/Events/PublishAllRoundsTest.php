<?php

use App\Actions\Events\DropAttendee;
use App\Actions\Events\PublishAllRounds;
use App\Actions\Events\UndropAttendee;
use App\Enums\RoundStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\GameScore;
use App\Models\Round;
use App\Models\User;
use App\Notifications\Events\RoundLiveNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function publishAllRoute(Event $event): string
{
    return route('events.rounds.publish-all', ['event' => $event->slug]);
}

test('publish all publishes round 1 and creates every remaining round of the schedule, live', function () {
    $event = roundRobinEvent(4);
    generatePairings($event);

    $this->actingAs(organiserOf($event))
        ->postJson(publishAllRoute($event))
        ->assertSuccessful()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.status', 'live')
        ->assertJsonPath('data.2.number', 3);

    $rounds = $event->rounds()->orderBy('number')->get();

    expect($rounds->pluck('status')->unique()->all())->toBe([RoundStatus::Live])
        ->and($rounds->map(fn (Round $round): array => pairingsOf($round))->all())
        ->toBe([scheduledPairs($event, 1), scheduledPairs($event, 2), scheduledPairs($event, 3)]);
});

test('publish all part way through needs no results from the rounds before', function () {
    $event = roundRobinEvent(4);
    generatePairings($event)->update(['status' => RoundStatus::Live]);

    $this->actingAs(organiserOf($event))
        ->postJson(publishAllRoute($event))
        ->assertSuccessful()
        ->assertJsonCount(3, 'data');

    expect(pairingsOf($event->rounds()->where('number', 3)->sole()))->toBe(scheduledPairs($event, 3));
});

test('publish all runs to the round count, starting the schedule again past its end', function () {
    $event = roundRobinEvent(4, ['round_count' => 5]);
    generatePairings($event);

    $this->actingAs(organiserOf($event))->postJson(publishAllRoute($event))->assertSuccessful();

    expect($event->rounds()->count())->toBe(5)
        ->and(pairingsOf($event->rounds()->where('number', 5)->sole()))->toBe(scheduledPairs($event, 2));
});

test('publish all is refused where it cannot run', function (Closure $setUp, string $reason) {
    $event = $setUp();
    $before = $event->rounds()->get(['id', 'status'])->toArray();

    $this->actingAs(organiserOf($event))
        ->postJson(publishAllRoute($event))
        ->assertUnprocessable()
        ->assertJsonPath('message', $reason);

    expect($event->rounds()->get(['id', 'status'])->toArray())->toBe($before);
})->with([
    'a swiss event' => [function (): Event {
        $event = pairableEvent();
        EventAttendee::factory()->count(4)->for($event)->withMember()->create();
        generatePairings($event);

        return $event;
    }, 'Only a Round Robin can publish every round at once.'],
    'before round 1 is paired' => [fn (): Event => roundRobinEvent(4), 'Pair Round 1 before publishing every round.'],
    'once every round is published' => [function (): Event {
        $event = roundRobinEvent(2);
        generatePairings($event)->update(['status' => RoundStatus::Live]);

        return $event;
    }, 'Every round is already published.'],
    'a draft round 1 the field has changed under' => [function (): Event {
        $event = roundRobinEvent(4);
        generatePairings($event);
        EventAttendee::factory()->for($event)->withMember()->create();

        return $event;
    }, 'The field has changed since Round 1 was paired. Pair it again before publishing.'],
]);

test('only an organiser may publish all', function () {
    $event = roundRobinEvent(4);
    generatePairings($event);

    $this->actingAs(playerOf($event))->postJson(publishAllRoute($event))->assertForbidden();

    expect($event->rounds()->count())->toBe(1);
});

test('publish all tells only the current round\'s players, saying every round is published', function () {
    $event = roundRobinEvent(4);
    generatePairings($event);

    $this->actingAs(organiserOf($event))->postJson(publishAllRoute($event))->assertSuccessful();

    $roundOne = $event->rounds()->where('number', 1)->sole();
    $notified = $roundOne->games()->with('attendees.members')->get()
        ->flatMap(fn (Game $game) => $game->attendees->flatMap->members);

    Notification::assertSentTimes(RoundLiveNotification::class, $notified->count());

    foreach ($notified as $player) {
        Notification::assertSentTo($player, RoundLiveNotification::class, fn (RoundLiveNotification $notification): bool => $notification->game->round_id === $roundOne->id
            && $notification->everyRoundPublished);
    }
});

/**
 * Enter a drawn Result for each of these Games, as an Organiser would.
 *
 * @param  iterable<Game>  $games
 */
function submitDraws(Event $event, User $organiser, iterable $games): void
{
    foreach ($games as $game) {
        test()->actingAs($organiser)
            ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
                'scores' => $game->attendees->mapWithKeys(fn (EventAttendee $attendee): array => [
                    $attendee->id => ['victory-points' => 15],
                ])->all(),
            ])
            ->assertSuccessful();
    }
}

/**
 * @return Collection<int, Game>
 */
function contestedGamesOf(Event $event, int $number): Collection
{
    return $event->rounds()->where('number', $number)->sole()
        ->games()->where('is_bye', false)->with('attendees.members')->get();
}

test('a published round tells its players when the round before it finishes and it becomes current', function () {
    $event = roundRobinEvent(4);
    generatePairings($event);
    $organiser = organiserOf($event);
    $this->actingAs($organiser)->postJson(publishAllRoute($event))->assertSuccessful();
    Notification::fake();

    [$first, $last] = contestedGamesOf($event, 1)->all();

    submitDraws($event, $organiser, [$first]);
    Notification::assertNotSentTo(User::all(), RoundLiveNotification::class);

    submitDraws($event, $organiser, [$last]);

    $roundTwo = contestedGamesOf($event, 2);
    $players = $roundTwo->flatMap(fn (Game $game) => $game->attendees->flatMap->members);

    Notification::assertSentTimes(RoundLiveNotification::class, $players->count());

    foreach ($players as $player) {
        Notification::assertSentTo($player, RoundLiveNotification::class, fn (RoundLiveNotification $notification): bool => $roundTwo->contains('id', $notification->game->id)
            && ! $notification->everyRoundPublished);
    }
});

test('results in a round played ahead of the current one tell nobody', function () {
    $event = roundRobinEvent(4);
    generatePairings($event);
    $organiser = organiserOf($event);
    $this->actingAs($organiser)->postJson(publishAllRoute($event))->assertSuccessful();
    Notification::fake();

    submitDraws($event, $organiser, contestedGamesOf($event, 2));

    Notification::assertNotSentTo(User::all(), RoundLiveNotification::class);
});

/**
 * A Round Robin of this many with every Round published, Round 1 current.
 */
function publishedRoundRobin(int $fieldSize): Event
{
    $event = roundRobinEvent($fieldSize);
    generatePairings($event);
    app(PublishAllRounds::class)->execute($event);

    return $event;
}

function roundNumbered(Event $event, int $number): Round
{
    return $event->rounds()->where('number', $number)->sole();
}

test('a drop turns the dropped attendee\'s unplayed games in later live rounds into byes for their opponents', function () {
    $event = publishedRoundRobin(4);
    $dropped = scheduledPairs($event, 1)[0][0];
    $roundOneBefore = pairingsOf(roundNumbered($event, 1));

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));

    expect(pairingsOf(roundNumbered($event, 1)))->toBe($roundOneBefore);

    $matchPoints = $event->scoreTypes()->where('slug', 'match-points')->sole();

    foreach ([2, 3] as $number) {
        $round = roundNumbered($event, $number);
        $stranded = collect(scheduledPairs($event, $number))->first(fn (array $pair): bool => in_array($dropped, $pair, true));
        $opponent = $stranded[0] === $dropped ? $stranded[1] : $stranded[0];

        expect(collect(pairingsOf($round))->flatten())->not->toContain($dropped)
            ->and(byesIn($round))->toBe([$opponent])
            ->and($round->games()->where('is_bye', true)->sole()->scores()->where('event_score_type_id', $matchPoints->id)->value('value'))->toEqual(3);
    }
});

test('a drop leaves a later game already played as it was', function () {
    $event = publishedRoundRobin(4);
    $organiser = organiserOf($event);
    $dropped = scheduledPairs($event, 1)[0][0];
    submitDraws($event, $organiser, contestedGamesOf($event, 2));

    app(DropAttendee::class)->execute(EventAttendee::findOrFail($dropped));

    expect(pairingsOf(roundNumbered($event, 2)))->toBe(scheduledPairs($event, 2))
        ->and(byesIn(roundNumbered($event, 3)))->toHaveCount(1);
});

test('reversing a drop puts the scheduled games back in later live rounds', function () {
    $event = publishedRoundRobin(4);
    $attendee = EventAttendee::findOrFail(scheduledPairs($event, 1)[0][0]);

    app(DropAttendee::class)->execute($attendee);
    app(UndropAttendee::class)->execute($attendee);

    foreach ([2, 3] as $number) {
        $round = roundNumbered($event, $number);

        expect(pairingsOf($round))->toBe(scheduledPairs($event, $number))
            ->and(byesIn($round))->toBe([])
            ->and(GameScore::query()->whereIn('game_id', $round->games()->select('id'))->exists())->toBeFalse();
    }
});

test('reversing a drop leaves a bye someone has entered a score on', function () {
    $event = publishedRoundRobin(4);
    $attendee = EventAttendee::findOrFail(scheduledPairs($event, 1)[0][0]);
    app(DropAttendee::class)->execute($attendee);

    $bye = roundNumbered($event, 2)->games()->where('is_bye', true)->with('attendees')->sole();
    $this->actingAs(organiserOf($event))
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $bye->id]), [
            'scores' => [$bye->attendees->sole()->id => ['victory-points' => 60]],
        ])
        ->assertSuccessful();

    app(UndropAttendee::class)->execute($attendee);

    expect(byesIn(roundNumbered($event, 2)))->toBe([$bye->attendees->sole()->id])
        ->and(collect(pairingsOf(roundNumbered($event, 2)))->flatten())->not->toContain($attendee->id)
        ->and(pairingsOf(roundNumbered($event, 3)))->toBe(scheduledPairs($event, 3));
});

test('a drop takes away the dropped attendee\'s own later byes, and reversing it gives them back', function () {
    $event = publishedRoundRobin(5);
    $attendee = EventAttendee::findOrFail(byesIn(roundNumbered($event, 3))[0]);

    app(DropAttendee::class)->execute($attendee);

    expect(byesIn(roundNumbered($event, 3)))->not->toContain($attendee->id);

    app(UndropAttendee::class)->execute($attendee);

    foreach ([2, 3, 4, 5] as $number) {
        $games = collect(pairingsOf(roundNumbered($event, $number)))->filter(fn (array $pair): bool => count($pair) === 2);

        expect($games->values()->all())->toEqualCanonicalizing(scheduledPairs($event, $number))
            ->and(byesIn(roundNumbered($event, $number)))->toHaveCount(1);
    }
});
