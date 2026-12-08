<?php

use App\Actions\Events\SendEventInvite;
use App\Enums\EventInviteRole;
use App\Enums\PairingFormat;
use App\Enums\RegistrationMode;
use App\Enums\RoundStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventInvite;
use App\Models\EventScheduleBlock;
use App\Models\GameSystem;
use App\Models\Round;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

test('an organiser edits the event a player reads', function () {
    $event = Event::factory()->published()->create([
        'name' => 'London Grand Tournament',
        'venue_city' => 'London',
    ]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'name' => 'London Grand Tournament 2027',
            'venue_city' => 'Croydon',
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.name', 'London Grand Tournament 2027')
        ->assertJsonPath('data.venue.city', 'Croydon');

    expect($event->refresh()->name)->toBe('London Grand Tournament 2027')
        ->and($event->venue_city)->toBe('Croydon');
});

test('the fields that would break credentials already sent, or move the event between states, are refused whatever the event', function () {
    $event = Event::factory()->published()->create([
        'slug' => 'london-grand-tournament',
        'attendee_size' => 2,
    ]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'slug' => 'something-else',
            'status' => 'draft',
        ])
        ->assertJsonValidationErrors(['slug', 'status']);

    expect($event->refresh()->slug)->toBe('london-grand-tournament');
});

test('the shape of an event is locked the moment somebody has entered', function () {
    $event = Event::factory()->published()->create(['attendee_size' => 2]);
    $system = GameSystem::factory()->create();
    EventAttendee::factory()->for($event)->create();

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'game_system_id' => $system->id,
            'attendee_size' => 1,
        ])
        ->assertJsonValidationErrors([
            'game_system_id' => 'their factions belong to the system they entered under',
            'attendee_size' => 'every entry was built at the current size',
        ]);

    expect($event->refresh()->attendee_size)->toBe(2)
        ->and($event->game_system_id)->not->toBe($system->id);
});

test('a cap below the parties already entered is refused rather than allowed to over-fill the event', function () {
    $event = Event::factory()->published()->create(['max_attendees' => 32]);
    EventAttendee::factory()->count(3)->for($event)->create();
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['max_attendees' => 2])
        ->assertJsonValidationErrors(['max_attendees']);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['max_attendees' => 3])
        ->assertSuccessful();

    expect($event->refresh()->max_attendees)->toBe(3);
});

test('moving the event leaves every schedule block where the organiser put it', function () {
    $event = Event::factory()->published()->create([
        'timezone' => 'Europe/London',
        'starts_at' => '2027-03-14T09:00:00+00:00',
        'ends_at' => '2027-03-15T18:00:00+00:00',
    ]);
    $block = EventScheduleBlock::factory()->for($event)->create([
        'starts_at' => '2027-03-14T09:00:00+00:00',
        'ends_at' => '2027-03-14T10:00:00+00:00',
    ]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'starts_at' => '2027-03-21T09:00:00+00:00',
            'ends_at' => '2027-03-22T18:00:00+00:00',
        ])
        ->assertSuccessful();

    expect($block->refresh()->starts_at->toIso8601String())->toBe('2027-03-14T09:00:00+00:00')
        ->and($block->day())->toBe('2027-03-14');
});

test('only an organiser of this event may edit it', function () {
    $event = Event::factory()->published()->create();
    $stranger = User::factory()->create();

    $this->patchJson(route('events.update', ['event' => $event->slug]), ['name' => 'Mine now'])
        ->assertUnauthorized();

    $this->actingAs($stranger)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['name' => 'Mine now'])
        ->assertForbidden();
});

test('an event the caller may not see answers not found', function () {
    $event = Event::factory()->draft()->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['name' => 'Mine now'])
        ->assertNotFound();
});

test('an organiser saves the settings of an event nobody else can see yet', function () {
    $event = Event::factory()->create(['status' => 'draft']);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['name' => 'Still being set up'])
        ->assertSuccessful()
        ->assertJsonPath('data.name', 'Still being set up');
});

test('an organiser reshapes an event nobody has entered yet', function () {
    $event = Event::factory()->published()->create(['attendee_size' => 1]);
    $system = GameSystem::factory()->create(['name' => 'Horus Heresy', 'slug' => 'horus-heresy']);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'game_system_id' => $system->id,
            'attendee_size' => 2,
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.game_system.slug', 'horus-heresy')
        ->assertJsonPath('data.attendee_size', 2);

    expect($event->refresh()->attendee_size)->toBe(2)
        ->and($event->game_system_id)->toBe($system->id);
});

test('a party bigger than a table holds, or a game system that does not exist, is refused', function () {
    $event = Event::factory()->published()->create(['attendee_size' => 2]);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), [
            'attendee_size' => 9,
            'game_system_id' => 9999,
        ])
        ->assertJsonValidationErrors(['attendee_size', 'game_system_id']);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['attendee_size' => 0])
        ->assertJsonValidationErrors(['attendee_size']);
});

test('an organiser gives an event its colour, and can take it away again', function () {
    $event = Event::factory()->published()->create();
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['colour' => '#c2410c'])
        ->assertSuccessful()
        ->assertJsonPath('data.colour', '#c2410c');

    expect($event->refresh()->colour)->toBe('#c2410c');

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['colour' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.colour', null);

    expect($event->refresh()->colour)->toBeNull();
});

test('an event colour is a six-digit hex', function (string $colour) {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['colour' => $colour])
        ->assertJsonValidationErrors(['colour']);
})->with([
    'named' => ['orange'],
    'no hash' => ['c2410c'],
    'short form' => ['#c40'],
    'not hex' => ['#c2410g'],
    'upper case' => ['#C2410C'],
]);

test('an organiser moves an event to another timezone while it has no schedule', function () {
    $event = Event::factory()->published()->create(['timezone' => 'Europe/London']);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['timezone' => 'America/New_York'])
        ->assertOk()
        ->assertJsonPath('data.timezone', 'America/New_York')
        ->assertJsonPath('data.timezone_is_fixed', false);

    expect($event->refresh()->timezone)->toBe('America/New_York');
});

test('the timezone is fixed once a schedule block exists, since every block was written in it', function () {
    $event = Event::factory()->published()->create(['timezone' => 'Europe/London']);
    EventScheduleBlock::factory()->for($event)->create();
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->getJson(route('events.show', ['event' => $event->slug]))
        ->assertJsonPath('data.timezone_is_fixed', true);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['timezone' => 'America/New_York'])
        ->assertJsonValidationErrors(['timezone' => 'schedule is written in it']);

    expect($event->refresh()->timezone)->toBe('Europe/London');
});

test('a timezone must be an iana identifier', function (string $timezone) {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['timezone' => $timezone])
        ->assertJsonValidationErrors(['timezone']);
})->with(['Croydon/High Street', 'GMT+1', '']);

test('any organiser sets who may enter, whatever state the event is in', function (string $status, Closure $organiserOf) {
    $event = Event::factory()->create(['status' => $status]);
    $organiser = $organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['registration_mode' => 'invite_only'])
        ->assertSuccessful()
        ->assertJsonPath('data.registration_mode', 'invite_only');

    expect($event->refresh()->registration_mode)->toBe(RegistrationMode::InviteOnly);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['registration_mode' => 'open'])
        ->assertSuccessful()
        ->assertJsonPath('data.registration_mode', 'open');
})->with([
    'draft' => ['draft'],
    'published' => ['published'],
    'active' => ['active'],
    'completed' => ['completed'],
])->with([
    'the lead organiser' => [fn (Event $event): User => organiserOf($event)],
    'a co-organiser' => [fn (Event $event): User => coOrganiserOf($event)],
]);

test('who may enter is open or invite only, and nothing else', function () {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['registration_mode' => 'members_only'])
        ->assertJsonValidationErrors(['registration_mode']);
});

test('only an organiser may set who may enter', function () {
    $event = Event::factory()->published()->create();

    $this->actingAs(User::factory()->create())
        ->patchJson(route('events.update', ['event' => $event->slug]), ['registration_mode' => 'invite_only'])
        ->assertForbidden();

    expect($event->refresh()->registration_mode)->toBe(RegistrationMode::Open);
});

test('going invite only keeps everyone already entered, and lets in only those holding an invite', function () {
    Notification::fake();

    $event = Event::factory()->published()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember()->create();
    $stranger = User::factory()->create();
    $expiredInvitee = User::factory()->create();
    $claimedInvitee = User::factory()->create();

    app(SendEventInvite::class)->handle($event, $expiredInvitee->email, EventInviteRole::Captain);
    app(SendEventInvite::class)->handle($event, $claimedInvitee->email, EventInviteRole::Captain);
    EventInvite::query()->where('user_id', $expiredInvitee->id)->update(['expires_at' => now()->subDay()]);
    EventInvite::query()->where('user_id', $claimedInvitee->id)->update(['revoked_at' => now(), 'token' => null]);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['registration_mode' => 'invite_only'])
        ->assertSuccessful();

    $event->refresh();

    expect($event->attendees()->whereKey($attendee->id)->whereNull('dropped_at')->exists())->toBeTrue()
        ->and($stranger->can('register', $event))->toBeFalse()
        ->and($expiredInvitee->can('register', $event))->toBeTrue()
        ->and($claimedInvitee->can('register', $event))->toBeTrue();
});

test('any organiser changes the pairing format while no round has been paired', function (string $format, Closure $organiserOf) {
    $event = Event::factory()->published()->create(['pairing_format' => PairingFormat::Swiss]);

    $this->actingAs($organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['pairing_format' => $format])
        ->assertSuccessful()
        ->assertJsonPath('data.pairing_format', $format)
        ->assertJsonPath('data.pairing_format_is_fixed', false);

    expect($event->refresh()->pairing_format->value)->toBe($format);
})->with(['round_robin', 'knockout', 'random'])->with([
    'the lead organiser' => [fn (Event $event): User => organiserOf($event)],
    'a co-organiser' => [fn (Event $event): User => coOrganiserOf($event)],
]);

test('the pairing format is fixed once a round has been paired, draft or not', function (RoundStatus $status) {
    $event = Event::factory()->active()->create(['pairing_format' => PairingFormat::Swiss]);
    Round::factory()->for($event)->create(['number' => 1, 'status' => $status]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['pairing_format' => 'knockout'])
        ->assertJsonValidationErrors(['pairing_format' => "Pairing format can't change once a round has been paired."]);

    expect($event->refresh()->pairing_format)->toBe(PairingFormat::Swiss);

    $this->actingAs($organiser)
        ->patchJson(route('events.update', ['event' => $event->slug]), ['name' => 'Renamed'])
        ->assertSuccessful()
        ->assertJsonPath('data.pairing_format_is_fixed', true);
})->with([
    'a draft round' => [RoundStatus::Draft],
    'a live round' => [RoundStatus::Live],
]);

test('a pairing format that is not offered is refused', function () {
    $event = Event::factory()->published()->create();

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['pairing_format' => 'ladder'])
        ->assertJsonValidationErrors(['pairing_format' => 'Choose a pairing format that is available.']);
});

test('a new pairing format lets go of the settings it cannot hold', function (string $format, bool $opposed, ?int $roundCount) {
    $event = Event::factory()
        ->published()
        ->settings(['requires_opposed_allegiance' => true, 'round_count' => 5])
        ->create(['pairing_format' => PairingFormat::Swiss]);

    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.update', ['event' => $event->slug]), ['pairing_format' => $format])
        ->assertSuccessful()
        ->assertJsonPath('data.requires_allegiance', $opposed);

    expect($event->refresh()->settings->requiresOpposedAllegiance)->toBe($opposed)
        ->and($event->settings->roundCount)->toBe($roundCount);
})->with([
    'a knockout holds neither' => ['knockout', false, null],
    'a round robin keeps its round count, but cannot oppose allegiances yet' => ['round_robin', false, 5],
    'a random event keeps both' => ['random', true, 5],
]);
