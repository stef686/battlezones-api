<?php

use App\Actions\Events\CancelEvent;
use App\Actions\Events\SendEventInvite;
use App\Enums\EventInviteRole;
use App\Enums\EventStatus;
use App\Enums\RegistrationMode;
use App\Exceptions\EventIsCancelled;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventPoll;
use App\Models\EventVote;
use App\Models\Faction;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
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
]);

test('cancelling an event already cancelled is refused, as any change to it is', function () {
    $event = Event::factory()->cancelled()->create();

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event), ['reason' => 'Twice over.'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');

    expect($event->refresh()->cancellation_reason)->toBeNull();
});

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

    expect(fn () => app(CancelEvent::class)->execute($stale, User::factory()->create(), 'Second thoughts.'))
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

/**
 * A cancelled doubles Event that was open for entry until it was called off.
 *
 * @return array{0: Event, 1: Faction}
 */
function cancelledOpenEvent(): array
{
    $event = Event::factory()->cancelled()->create([
        'attendee_size' => 2,
        'registration_mode' => RegistrationMode::Open,
        'registration_closes_at' => now()->addWeek(),
    ]);

    return [$event, Faction::factory()->create(['game_system_id' => $event->game_system_id])];
}

test('nobody enters a cancelled event, and nobody is offered to', function (bool $asOrganiser) {
    Notification::fake();

    [$event, $faction] = cancelledOpenEvent();
    $user = $asOrganiser ? organiserOf($event) : User::factory()->create();

    $this->actingAs($user)
        ->getJson(route('events.show', $event))
        ->assertJsonPath('data.viewer.permissions.register', false);

    $this->actingAs($user)
        ->postJson(route('events.attendees.store', ['event' => $event->slug]), [
            'name' => 'Sons of Terra',
            'players' => [
                ['email' => $user->email, 'faction_id' => $faction->id],
                ['name' => 'Tarik Torgaddon', 'email' => 'tarik@example.com', 'faction_id' => $faction->id],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');

    expect($event->attendees()->count())->toBe(0);
})->with(['a player' => false, 'an organiser' => true]);

test('a captain cannot add a partner to a team in a cancelled event', function () {
    Notification::fake();

    [$event, $faction] = cancelledOpenEvent();
    $captain = User::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($captain)->create();

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'email' => 'tarik@example.com',
            'faction_id' => $faction->id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This event was cancelled, so nothing in it can change.');

    expect($attendee->fresh()->members)->toHaveCount(1);
    Notification::assertNothingSent();
});

test('nobody is invited into a cancelled event', function () {
    Notification::fake();

    [$event] = cancelledOpenEvent();

    expect(fn () => app(SendEventInvite::class)->handle($event, 'late@example.com', EventInviteRole::Captain))
        ->toThrow(EventIsCancelled::class);

    expect($event->invites()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('cancelling closes every poll not already closed, keeps the ballots cast, and opens nothing', function () {
    $this->freezeSecond();
    $event = Event::factory()->active()->create();
    $open = EventPoll::factory()->open()->for($event)->create();
    $ballot = EventVote::factory()->for($open, 'poll')->create();
    $unopened = EventPoll::factory()->for($event)->create();
    $scheduled = EventPoll::factory()->for($event)->create(['opens_at' => now()->addHour()]);
    $closed = EventPoll::factory()->closed()->for($event)->create();
    $closedAt = $closed->closes_at;
    $elsewhere = EventPoll::factory()->open()->create();

    $this->actingAs(organiserOf($event))
        ->postJson(route('events.cancel', $event))
        ->assertSuccessful();

    expect($open->refresh()->closes_at?->equalTo(now()))->toBeTrue()
        ->and($open->isOpen())->toBeFalse()
        ->and($ballot->fresh())->not->toBeNull()
        ->and($unopened->refresh()->opens_at)->toBeNull()
        ->and($scheduled->refresh()->opens_at->isFuture())->toBeTrue()
        ->and($closed->refresh()->closes_at->equalTo($closedAt))->toBeTrue()
        ->and($elsewhere->refresh()->isOpen())->toBeTrue();

    $this->travel(2)->hours();

    expect($scheduled->refresh()->isOpen())->toBeFalse()
        ->and($unopened->refresh()->isOpen())->toBeFalse();
});

test('a cancel that loses its race closes no polls', function () {
    $event = Event::factory()->published()->create();
    $open = EventPoll::factory()->open()->for($event)->create();
    $stale = Event::query()->findOrFail($event->id);
    $event->update(['status' => EventStatus::Completed]);

    expect(fn () => app(CancelEvent::class)->execute($stale, User::factory()->create()))->toThrow(ValidationException::class);

    expect($open->refresh()->isOpen())->toBeTrue();
});
