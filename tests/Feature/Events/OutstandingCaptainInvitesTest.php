<?php

use App\Actions\Events\SendEventInvite;
use App\Actions\Users\ClaimAccount;
use App\Enums\EventInviteRole;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventInvite;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();

    // Send times are compared to the second; a tick between sending and
    // asserting would fail the comparison.
    $this->freezeTime();
});

function inviteCaptainTo(Event $event, string $email, ?string $name = null): EventInvite
{
    return app(SendEventInvite::class)->handle($event, $email, EventInviteRole::Captain, $name);
}

function outstandingInvitesRoute(Event $event): string
{
    return route('events.invites.index', ['event' => $event->slug]);
}

test('an organiser sees the captains they invited who have not entered yet', function () {
    $event = Event::factory()->published()->create();
    $named = inviteCaptainTo($event, 'horus@example.com', 'Horus Lupercal');
    $unnamed = inviteCaptainTo($event, 'nameless@example.com');

    $this->actingAs(organiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertSuccessful()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $named->id)
        ->assertJsonPath('data.0.name', 'Horus Lupercal')
        ->assertJsonPath('data.0.email', 'horus@example.com')
        ->assertJsonPath('data.0.sent_at', now()->toIso8601ZuluString())
        ->assertJsonPath('data.0.has_expired', false)
        ->assertJsonPath('data.1.id', $unnamed->id)
        ->assertJsonPath('data.1.email', 'nameless@example.com');
});

test('an invite past its expiry is listed as expired', function () {
    $event = Event::factory()->published()->create();
    inviteCaptainTo($event, 'late@example.com')->update(['expires_at' => now()->subDay()]);

    $this->actingAs(organiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertSuccessful()
        ->assertJsonPath('data.0.has_expired', true);
});

test('a captain who has entered, and a partner\'s invite, are not listed', function () {
    $event = Event::factory()->published()->create();
    $entered = inviteCaptainTo($event, 'entered@example.com');
    $attendee = EventAttendee::factory()->for($event)->create();
    $attendee->memberships()->create(['user_id' => $entered->user_id, 'event_id' => $event->id]);

    $partner = User::factory()->create();
    app(SendEventInvite::class)->handle($event, $partner->email, EventInviteRole::Player, attendee: $attendee);

    $waiting = inviteCaptainTo($event, 'waiting@example.com');

    $this->actingAs(organiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $waiting->id);
});

test('any organiser may read the invites, and nobody else', function () {
    $event = Event::factory()->published()->create();
    inviteCaptainTo($event, 'horus@example.com');

    $this->actingAs(coOrganiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertSuccessful()
        ->assertJsonCount(1, 'data');

    $this->actingAs(playerOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertForbidden();
});

test('a guest is asked to sign in', function () {
    $event = Event::factory()->published()->create();

    $this->getJson(outstandingInvitesRoute($event))->assertUnauthorized();
});

test('an event only its organisers can see answers not found to anyone else', function ($status) {
    $event = Event::factory()->create(['status' => $status]);

    $this->actingAs(coOrganiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertSuccessful();

    $this->actingAs(playerOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertNotFound();
})->with('hidden event statuses');

test('sending an invite again renews the same invite, and the list shows when it went', function () {
    $event = Event::factory()->published()->create();
    $invite = inviteCaptainTo($event, 'horus@example.com', 'Horus Lupercal');
    $organiser = organiserOf($event);

    // The Event has ended and the Invite has lapsed, but the Organiser has not
    // completed it yet.
    $this->travelTo($event->ends_at->copy()->addDays(3));

    $this->actingAs($organiser)
        ->getJson(outstandingInvitesRoute($event))
        ->assertJsonPath('data.0.has_expired', true);

    $this->actingAs($organiser)
        ->postJson(route('events.invites.store', ['event' => $event->slug]), ['email' => 'horus@example.com'])
        ->assertCreated()
        ->assertJsonPath('data.id', $invite->id);

    expect(EventInvite::query()->where('event_id', $event->id)->count())->toBe(1);

    $this->actingAs($organiser)
        ->getJson(outstandingInvitesRoute($event))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sent_at', now()->toIso8601ZuluString())
        ->assertJsonPath('data.0.has_expired', false);
});

test('sending again to a claimed account still records when it went', function () {
    $event = Event::factory()->published()->create();
    $captain = User::factory()->create(['email' => 'horus@example.com']);
    $organiser = organiserOf($event);
    app(SendEventInvite::class)->handle($event, $captain->email, EventInviteRole::Captain, invitedBy: $organiser);

    $this->travel(1)->hours();

    $this->actingAs($organiser)
        ->postJson(route('events.invites.store', ['event' => $event->slug]), ['email' => 'horus@example.com'])
        ->assertCreated();

    $this->actingAs($organiser)
        ->getJson(outstandingInvitesRoute($event))
        ->assertJsonPath('data.0.sent_at', now()->toIso8601ZuluString());
});

test('claiming an account does not change when its invite was sent', function () {
    $event = Event::factory()->published()->create();
    $invite = inviteCaptainTo($event, 'horus@example.com');
    $sentAt = now()->toIso8601ZuluString();

    $this->travel(1)->hours();
    app(ClaimAccount::class)->handle($invite->user, 'a-long-enough-password');

    $this->actingAs(organiserOf($event))
        ->getJson(outstandingInvitesRoute($event))
        ->assertJsonPath('data.0.sent_at', $sentAt);
});
