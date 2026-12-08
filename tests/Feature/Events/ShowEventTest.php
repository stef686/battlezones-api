<?php

use App\Enums\EventOrganiserRole;
use App\Enums\PairingFormat;
use App\Enums\RegistrationMode;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventDocument;
use App\Models\Round;
use App\Models\User;

test('it returns a published event by slug', function () {
    $event = Event::factory()->published()->create(['slug' => 'londongt-2026']);

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.slug', 'londongt-2026')
        ->assertJsonPath('data.status', 'published');
});

test('it carries the wall clock the event is run on', function () {
    // Every schedule time is read and written in the Event's own zone, so a
    // form building a timestamp cannot fall back on the reader's phone.
    $event = Event::factory()->published()->create(['timezone' => 'Europe/London']);

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.timezone', 'Europe/London');
});

test('it is a public endpoint requiring no auth', function () {
    $event = Event::factory()->active()->create();

    $this->getJson(route('events.show', $event))->assertSuccessful();
});

test('it returns 404 for a draft event', function () {
    $event = Event::factory()->draft()->create();

    $this->getJson(route('events.show', $event))->assertNotFound();
});

test('anyone holding the link opens a cancelled event, and reads when and why it was called off', function (bool $signedIn) {
    $event = Event::factory()->cancelled()->create([
        'cancelled_at' => '2026-09-01 10:00:00',
        'cancellation_reason' => 'The venue flooded.',
    ]);

    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled_at', '2026-09-01T10:00:00Z')
        ->assertJsonPath('data.cancellation_reason', 'The venue flooded.');
})->with(['a guest' => false, 'any user' => true]);

test('an Organiser reads their own Event before it is public', function (string $status) {
    $event = Event::factory()->create(['status' => $status]);

    $this->actingAs(organiserOf($event))
        ->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.status', $status)
        ->assertJsonPath('data.viewer.is_organiser', true);
})->with(['draft']);

test('a Player of an Event that is not public still finds nothing', function (string $status) {
    $event = Event::factory()->create(['status' => $status]);
    $player = User::factory()->create();
    EventAttendee::factory()->for($event)->withMember($player)->create();

    $this->actingAs($player)
        ->getJson(route('events.show', $event))
        ->assertNotFound();
})->with(['draft']);

test('it returns 404 for a non-existent slug', function () {
    $this->getJson(route('events.show', 'does-not-exist'))->assertNotFound();
});

test('it includes documents in the detail response', function () {
    $event = Event::factory()->published()->create();
    EventDocument::factory()->count(2)->for($event)->create();

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonCount(2, 'data.documents');
});

test('it includes game system and venue details', function () {
    $event = Event::factory()->published()->create([
        'venue_name' => 'Example Hall',
        'venue_city' => 'London',
    ]);

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.venue.name', 'Example Hall')
        ->assertJsonPath('data.venue.city', 'London')
        ->assertJsonPath('data.game_system.id', $event->game_system_id);
});

test('viewer is null for an anonymous request', function () {
    $event = Event::factory()->published()->create();

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.viewer', null);
});

test('an Organiser sees what they may do at the Event', function () {
    $event = Event::factory()->published()->create();
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.viewer.is_organiser', true)
        ->assertJsonPath('data.viewer.is_lead_organiser', true)
        ->assertJsonPath('data.viewer.is_attendee', false)
        ->assertJsonPath('data.viewer.attendee_id', null)
        ->assertJsonPath('data.viewer.permissions.organise', true)
        ->assertJsonPath('data.viewer.permissions.manage_organisers', true);
});

test('an Attendee sees which Attendee they are', function () {
    $event = Event::factory()->published()->create();
    $player = User::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($player)->create();

    $this->actingAs($player)
        ->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.viewer.is_attendee', true)
        ->assertJsonPath('data.viewer.attendee_id', $attendee->id)
        ->assertJsonPath('data.viewer.is_organiser', false)
        ->assertJsonPath('data.viewer.permissions.organise', false)
        ->assertJsonPath('data.viewer.permissions.manage_organisers', false);
});

test('viewer permissions follow the policies rather than a copy of them', function () {
    $event = Event::factory()->published()->create(['registration_closes_at' => now()->subDay()]);
    $player = User::factory()->create();

    $this->actingAs($player)
        ->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.viewer.permissions.register', false);

    $event->forceFill(['registration_closes_at' => now()->addDay()])->save();

    $this->actingAs($player)
        ->getJson(route('events.show', $event))
        ->assertJsonPath('data.viewer.permissions.register', true);
});

test('an appointed Organiser who does not lead cannot manage Organisers', function () {
    $event = Event::factory()->published()->create();
    organiserOf($event);

    $assistant = User::factory()->create();
    $event->organisers()->attach($assistant, ['role' => EventOrganiserRole::Organiser->value]);

    $this->actingAs($assistant)
        ->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.viewer.is_organiser', true)
        ->assertJsonPath('data.viewer.is_lead_organiser', false)
        ->assertJsonPath('data.viewer.permissions.organise', true)
        ->assertJsonPath('data.viewer.permissions.manage_organisers', false);
});

test('anyone reads who may enter the event', function () {
    $event = Event::factory()->published()->create(['registration_mode' => RegistrationMode::InviteOnly]);

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.registration_mode', 'invite_only');
});

test('it says whether the event is taking entries at all, whoever is asking', function (Closure $event, bool $takingEntries) {
    $event = $event();

    $this->getJson(route('events.show', $event))
        ->assertSuccessful()
        ->assertJsonPath('data.is_taking_entries', $takingEntries);
})->with([
    'published' => [fn (): Event => Event::factory()->published()->create(), true],
    'active' => [fn (): Event => Event::factory()->active()->create(), true],
    'completed' => [fn (): Event => Event::factory()->completed()->create(), false],
    'cancelled' => [fn (): Event => Event::factory()->cancelled()->create(), false],
    'entry closed' => [fn (): Event => Event::factory()->published()->create(['registration_closes_at' => now()->subDay()]), false],
    'full' => [function (): Event {
        $event = Event::factory()->published()->create(['max_attendees' => 1]);
        EventAttendee::factory()->for($event)->withMember()->create();

        return $event;
    }, false],
    'field fixed at round 1' => [function (): Event {
        $event = Event::factory()->active()->create(['pairing_format' => PairingFormat::RoundRobin]);
        Round::factory()->for($event)->live()->create(['number' => 1]);

        return $event;
    }, false],
]);
