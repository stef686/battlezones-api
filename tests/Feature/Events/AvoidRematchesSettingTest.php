<?php

use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Models\Event;
use App\Models\Round;

function updateEventRoute(Event $event): string
{
    return route('events.update', ['event' => $event->slug]);
}

test('an organiser turns avoiding rematches off and on again at any time', function () {
    $event = Event::factory()->active()->create(['pairing_format' => PairingFormat::Random]);
    Round::factory()->for($event)->create(['number' => 1, 'status' => RoundStatus::Live]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => false]])
        ->assertSuccessful()
        ->assertJsonPath('data.avoids_rematches', false);

    expect($event->refresh()->settings->avoidsRematches)->toBeFalse();

    $this->actingAs($organiser)
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => true]])
        ->assertJsonPath('data.avoids_rematches', true);
});

test('changing the setting leaves the other settings as they were', function () {
    $event = Event::factory()->published()->settings(['round_count' => 4, 'requires_opposed_allegiance' => true])
        ->create(['pairing_format' => PairingFormat::Random]);

    $this->actingAs(organiserOf($event))
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => false]])
        ->assertSuccessful();

    expect($event->refresh()->settings->roundCount)->toBe(4)
        ->and($event->settings->requiresOpposedAllegiance)->toBeTrue();
});

test('avoiding rematches is refused on edit for any format but random, including the one being changed to', function (PairingFormat $format, array $body) {
    $event = Event::factory()->published()->create(['pairing_format' => $format]);

    $this->actingAs(organiserOf($event))
        ->patchJson(updateEventRoute($event), $body)
        ->assertJsonValidationErrors(['settings.avoids_rematches' => 'Only a random event can choose whether to avoid rematches.']);

    expect($event->refresh()->settings->avoidsRematches)->toBeTrue();
})->with([
    'a swiss event' => [PairingFormat::Swiss, ['settings' => ['avoids_rematches' => false]]],
    'a random event being made swiss' => [PairingFormat::Random, ['pairing_format' => 'swiss', 'settings' => ['avoids_rematches' => false]]],
    'a swiss event, sent empty' => [PairingFormat::Swiss, ['settings' => ['avoids_rematches' => null]]],
]);

test('an event being made random may turn avoiding rematches off with it', function () {
    $event = Event::factory()->published()->create(['pairing_format' => PairingFormat::Swiss]);

    $this->actingAs(organiserOf($event))
        ->patchJson(updateEventRoute($event), ['pairing_format' => 'random', 'settings' => ['avoids_rematches' => false]])
        ->assertSuccessful()
        ->assertJsonPath('data.avoids_rematches', false);
});

test('no other setting is taken on edit', function () {
    $event = Event::factory()->published()->create(['pairing_format' => PairingFormat::Random]);

    $this->actingAs(organiserOf($event))
        ->patchJson(updateEventRoute($event), ['settings' => ['round_count' => 3]])
        ->assertJsonValidationErrors(['settings']);
});

test('a player cannot change it', function () {
    $event = Event::factory()->active()->create(['pairing_format' => PairingFormat::Random]);

    $this->actingAs(playerOf($event))
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => false]])
        ->assertForbidden();
});

test('a format changed away from random keeps the choice, and an empty value cannot reset it', function () {
    $event = Event::factory()->published()->settings(['avoids_rematches' => false])->create(['pairing_format' => PairingFormat::Random]);
    $organiser = organiserOf($event);

    $this->actingAs($organiser)->patchJson(updateEventRoute($event), ['pairing_format' => 'swiss'])->assertSuccessful();
    $this->actingAs($organiser)
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => null]])
        ->assertUnprocessable();

    expect($event->refresh()->settings->avoidsRematches)->toBeFalse();
});

test('a setting written elsewhere since the request read the event is kept', function () {
    $event = Event::factory()->published()->create(['pairing_format' => PairingFormat::Random]);
    $organiser = organiserOf($event);
    $written = false;

    // An admin turns Standings on just after this request has bound the Event.
    Event::retrieved(function (Event $retrieved) use ($event, &$written): void {
        if ($written || $retrieved->isNot($event)) {
            return;
        }

        $written = true;
        DB::table('events')->where('id', $event->getKey())->update([
            'settings' => json_encode($retrieved->settings->with(['standings_visible' => true])->toArray()),
        ]);
    });

    $this->actingAs($organiser)
        ->patchJson(updateEventRoute($event), ['settings' => ['avoids_rematches' => false]])
        ->assertSuccessful();

    expect($written)->toBeTrue()
        ->and($event->refresh()->settings->standingsVisible)->toBeTrue()
        ->and($event->settings->avoidsRematches)->toBeFalse();
});
