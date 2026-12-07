<?php

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventPoll;
use App\Models\EventScheduleBlock;
use App\Models\FeedbackInvitation;
use App\Models\FeedbackQuestion;
use App\Models\FeedbackResponse;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use Database\Seeders\FeedbackQuestionSeeder;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * Every write route that hangs off a single Event, read from the router so
 * that a route added tomorrow is in the list without anyone adding it.
 *
 * @return list<RoutingRoute>
 */
function eventScopedWriteRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/events/{event'))
        ->reject(fn (RoutingRoute $route): bool => array_diff($route->methods(), ['GET', 'HEAD']) === [])
        ->values()
        ->all();
}

/**
 * A Cancelled Event with one of everything a write route can address.
 *
 * @return array{event: Event, lead: User, coOrganiser: User, player: User, parameters: array<string, int|string>}
 */
function cancelledEventWithEverything(): array
{
    $event = Event::factory()->active()->create();
    $lead = organiserOf($event);
    $coOrganiser = coOrganiserOf($event);
    $player = User::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($player)->create();
    $round = Round::factory()->live()->for($event)->create(['number' => 1]);
    $game = Game::factory()->for($round)->create();
    $poll = EventPoll::factory()->for($event)->create();
    $block = EventScheduleBlock::factory()->for($event)->create();

    $event->update(['status' => EventStatus::Cancelled, 'cancelled_at' => now()]);

    return [
        'event' => $event,
        'lead' => $lead,
        'coOrganiser' => $coOrganiser,
        'player' => $player,
        'parameters' => [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $player->id,
            'membership' => $attendee->memberships()->firstOrFail()->id,
            'round' => $round->id,
            'game' => $game->id,
            'poll' => $poll->id,
            'block' => $block->id,
            'user' => $coOrganiser->id,
        ],
    ];
}

test('every write to a cancelled event is refused, whoever makes it, saying the event was cancelled', function (string $who) {
    $world = cancelledEventWithEverything();
    $routes = eventScopedWriteRoutes();

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $missing = array_diff($route->parameterNames(), array_keys($world['parameters']));
        expect($missing)->toBe([], "Teach this test how to address {$route->uri()}");

        $method = collect($route->methods())->reject(fn (string $method): bool => $method === 'HEAD')->first();
        $url = url(str_replace(
            array_map(fn (string $name): string => '{'.$name.'}', $route->parameterNames()),
            array_map(fn (string $name): string => (string) $world['parameters'][$name], $route->parameterNames()),
            preg_replace('/\{(\w+):\w+\}/', '{$1}', $route->uri()),
        ));

        $this->actingAs($world[$who])
            ->json($method, $url)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');
    }
})->with(['a player' => 'player', 'a co-organiser' => 'coOrganiser', 'the lead' => 'lead']);

test('a guest writing to a cancelled event is still asked to sign in first', function () {
    $event = Event::factory()->cancelled()->create();

    $this->patchJson(route('events.update', $event), ['name' => 'Renamed'])->assertUnauthorized();
});

test('the feedback form for a cancelled event is refused, and takes no answers', function () {
    $this->seed(FeedbackQuestionSeeder::class);
    $event = Event::factory()->cancelled()->create();
    $plainToken = 'aVeryLongRandomTokenForACancelledEvent';
    FeedbackInvitation::factory()->for($event)->create(['token' => FeedbackInvitation::hashToken($plainToken)]);

    $this->getJson(route('feedback.show', ['token' => $plainToken]))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');

    $question = FeedbackQuestion::query()->where('type', 'rating')->firstOrFail();

    $this->postJson(route('feedback.store', ['token' => $plainToken]), [
        'answers' => [['question_id' => $question->id, 'rating' => 5]],
    ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');

    expect(FeedbackResponse::query()->where('event_id', $event->id)->exists())->toBeFalse();
});

test('a cancelled event offers nobody anything to change, but its organisers can still read their side of it', function (string $who, bool $organises) {
    $world = cancelledEventWithEverything();

    $permissions = $this->actingAs($world[$who])
        ->getJson(route('events.show', $world['event']))
        ->assertSuccessful()
        ->json('data.viewer.permissions');

    expect($permissions['organise'])->toBe($organises)
        ->and(array_unique(array_values(array_diff_key($permissions, ['organise' => true]))))->toBe([false]);
})->with([
    'a player' => ['player', false],
    'a co-organiser' => ['coOrganiser', true],
    'the lead' => ['lead', true],
]);
