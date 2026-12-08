<?php

use App\Enums\EventOrganiserRole;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;

test('it returns rounds for a completed event', function () {
    $event = Event::factory()->completed()->create();
    Round::factory()->for($event)->live()->create(['number' => 1]);

    $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data');
});

test('it returns 404 for events without rounds visibility', function (string $state) {
    $event = Event::factory()->{$state}()->create();
    Round::factory()->for($event)->live()->create(['number' => 1]);

    $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertNotFound();
})->with(['draft', 'published']);

test('it returns rounds ordered by number for an active event', function () {
    $event = Event::factory()->active()->create();

    Round::factory()->for($event)->live()->create(['number' => 3]);
    Round::factory()->for($event)->live()->create(['number' => 1]);
    Round::factory()->for($event)->live()->create(['number' => 2]);

    $response = $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(3, 'data');

    expect(collect($response->json('data'))->pluck('number')->all())
        ->toEqual([1, 2, 3]);
});

test('it does not leak rounds from other events', function () {
    $event = Event::factory()->active()->create();
    $otherEvent = Event::factory()->active()->create();

    Round::factory()->for($event)->live()->create(['number' => 1]);
    Round::factory()->for($otherEvent)->count(3)->create();

    $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data');
});

test('it is a public endpoint requiring no auth', function () {
    $event = Event::factory()->active()->create();

    $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful();
});

test('it returns 404 for a nonexistent event slug', function () {
    $this->getJson(route('events.rounds.index', ['event' => 'does-not-exist']))
        ->assertNotFound();
});

test('it hides draft rounds from players', function () {
    $event = Event::factory()->active()->create();

    Round::factory()->for($event)->live()->create(['number' => 1]);
    Round::factory()->for($event)->create(['number' => 2]);

    $response = $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data');

    expect($response->json('data.0.number'))->toBe(1);
});

test('it shows draft rounds to organisers', function () {
    $event = Event::factory()->active()->create();
    $organiser = User::factory()->create();
    $event->organisers()->attach($organiser, ['role' => EventOrganiserRole::Lead->value]);

    Round::factory()->for($event)->live()->create(['number' => 1]);
    Round::factory()->for($event)->create(['number' => 2]);

    $this->actingAs($organiser)
        ->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(2, 'data');
});

test('an organiser lists the rounds of their own event before it is under way', function (EventStatus $status) {
    $event = Event::factory()->create(['status' => $status]);
    $round = Round::factory()->for($event)->live()->create(['number' => 1]);

    $this->actingAs(coOrganiserOf($event))
        ->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $round->id);
})->with('statuses before rounds are public');

test('its own players still cannot list the rounds before the event is under way', function (EventStatus $status) {
    $event = Event::factory()->create(['status' => $status]);
    Round::factory()->for($event)->live()->create(['number' => 1]);

    $this->actingAs(playerOf($event))
        ->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertNotFound();
})->with('statuses before rounds are public');

test('each round says whether it is the one being played', function () {
    $event = Event::factory()->active()->create();
    $first = Round::factory()->for($event)->live()->create(['number' => 1]);
    $second = Round::factory()->for($event)->live()->create(['number' => 2]);
    Game::factory()->for($first)->create(['submitted_at' => now()]);
    Game::factory()->for($second)->create();
    Game::factory()->for(Round::factory()->for($event)->live()->create(['number' => 3]))->create();

    $response = $this->getJson(route('events.rounds.index', ['event' => $event->slug]))->assertSuccessful();

    expect(collect($response->json('data'))->pluck('is_current')->all())->toBe([false, true, false]);
});
