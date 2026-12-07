<?php

use App\Actions\Events\CancelEvent;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

test('the lead organiser cancels an event, saying why, and gets it back as they now see it', function (EventStatus $status) {
    $this->freezeSecond();
    $event = Event::factory()->create(['status' => $status]);

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event), ['reason' => 'The venue flooded.'])
        ->assertSuccessful()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled_at', now()->toIso8601ZuluString())
        ->assertJsonPath('data.cancellation_reason', 'The venue flooded.')
        ->assertJsonPath('data.viewer.permissions.cancel', false);

    $event->refresh();

    expect($event->status)->toBe(EventStatus::Cancelled)
        ->and($event->cancelled_at?->equalTo(now()))->toBeTrue()
        ->and($event->cancellation_reason)->toBe('The venue flooded.');
})->with([EventStatus::Published, EventStatus::Active]);

test('a reason is not needed to cancel', function () {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.cancellation_reason', null);

    expect($event->refresh()->status)->toBe(EventStatus::Cancelled);
});

test('a reason over five hundred characters is refused', function () {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event), ['reason' => str_repeat('a', 501)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    expect($event->refresh()->status)->toBe(EventStatus::Published);
});

test('only a published or active event can be cancelled, and the refusal says why', function (EventStatus $status, string $message) {
    $event = Event::factory()->create(['status' => $status]);

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => $message]);

    expect($event->refresh()->status)->toBe($status)
        ->and($event->cancelled_at)->toBeNull();
})->with([
    'draft' => [EventStatus::Draft, 'A draft has not been published, so there is nothing to cancel. Delete it or leave it unpublished.'],
    'completed' => [EventStatus::Completed, 'This event has already finished, so it cannot be cancelled.'],
    'cancelled' => [EventStatus::Cancelled, 'This event has already been cancelled.'],
]);

test('a co-organiser or a reader who does not run the event cannot cancel it', function (string $who) {
    $event = Event::factory()->published()->create();
    organiserOf($event);

    $reader = $who === 'co-organiser' ? coOrganiserOf($event) : User::factory()->create();

    $this->actingAs($reader)
        ->postJson(route('events.cancel', $event))
        ->assertForbidden();

    expect($event->refresh()->status)->toBe(EventStatus::Published);
})->with(['co-organiser', 'stranger']);

test('a guest is asked to sign in', function () {
    $this->postJson(route('events.cancel', Event::factory()->published()->create()))->assertUnauthorized();
});

test('an admin may cancel, so the admin panel keeps its repair path', function () {
    $event = Event::factory()->published()->create();

    expect(Gate::forUser(User::factory()->admin()->create())->allows('cancel', $event))->toBeTrue();
});

test('a cancel that loses a race lands nothing and is told what the event now is', function (EventStatus $winner, string $message) {
    $event = Event::factory()->published()->create();

    // Read before the winner wrote, as the losing request would have.
    $stale = Event::query()->findOrFail($event->id);
    $event->update(['status' => $winner, 'cancelled_at' => $winner === EventStatus::Cancelled ? now()->subMinute() : null]);

    expect(fn () => app(CancelEvent::class)->execute($stale, 'Second thoughts.'))
        ->toThrow(ValidationException::class, $message);

    expect($event->refresh()->status)->toBe($winner)
        ->and($event->cancellation_reason)->toBeNull();
})->with([
    'another cancel' => [EventStatus::Cancelled, 'This event has already been cancelled.'],
    'an unpublish' => [EventStatus::Draft, 'A draft has not been published, so there is nothing to cancel.'],
]);

test('the event tells its lead whether they may cancel it', function (EventStatus $status, bool $mayCancel) {
    $event = Event::factory()->create(['status' => $status]);
    $lead = organiserOf($event);

    $this->actingAs($lead)
        ->getJson(route('events.show', $event))
        ->assertJsonPath('data.viewer.permissions.cancel', $mayCancel);
})->with([
    'draft' => [EventStatus::Draft, false],
    'published' => [EventStatus::Published, true],
    'active' => [EventStatus::Active, true],
    'completed' => [EventStatus::Completed, false],
    'cancelled' => [EventStatus::Cancelled, false],
]);

test('a co-organiser is never offered the cancel control', function () {
    $event = Event::factory()->published()->create();
    organiserOf($event);

    $this->actingAs(coOrganiserOf($event))
        ->getJson(route('events.show', $event))
        ->assertJsonPath('data.viewer.permissions.cancel', false);
});

test('a guest reads the live rounds and standings of a cancelled event, but not a draft round', function () {
    $event = pairableEvent(['standings_visible' => true]);
    $event->update(['status' => EventStatus::Cancelled]);
    $live = Round::factory()->for($event)->live()->create(['number' => 1]);
    $draft = Round::factory()->for($event)->create(['number' => 2]);

    $this->getJson(route('events.rounds.index', ['event' => $event->slug]))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $live->id);

    $this->getJson(route('events.rounds.show', ['event' => $event->slug, 'round' => $live->id]))->assertSuccessful();
    $this->getJson(route('events.rounds.show', ['event' => $event->slug, 'round' => $draft->id]))->assertNotFound();

    $this->getJson(route('events.standings.index', ['event' => $event->slug]))->assertSuccessful();
});

test('a cancelled event is not listed', function () {
    Event::factory()->cancelled()->create();

    $this->getJson(route('events.index'))
        ->assertSuccessful()
        ->assertJsonCount(0, 'data');
});
