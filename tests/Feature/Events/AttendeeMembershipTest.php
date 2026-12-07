<?php

use App\Actions\Events\RemoveAttendeeMember;
use App\Actions\Events\SendEventInvite;
use App\Enums\EventInviteRole;
use App\Enums\EventOrganiserRole;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventAttendeeMembership;
use App\Models\EventInvite;
use App\Models\Faction;
use App\Models\User;
use App\Notifications\Events\EventInviteNotification;
use App\Notifications\Events\RemovedFromEventNotification;
use App\Services\Frontend;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * @return array{0: Event, 1: EventAttendee, 2: User, 3: Faction}
 */
function teamOfOneSoFar(array $eventAttributes = []): array
{
    $event = Event::factory()->published()->create([
        'attendee_size' => 2,
        ...$eventAttributes,
    ]);
    $captain = User::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($captain)->create(['name' => 'Sons of Terra']);

    return [$event, $attendee, $captain, Faction::factory()->create(['game_system_id' => $event->game_system_id])];
}

/**
 * Seat this Player in the team, as a Captain adding them would, and return
 * the seat every member endpoint addresses.
 */
function partnerIn(EventAttendee $attendee, User $partner): EventAttendeeMembership
{
    $attendee->members()->attach($partner, ['event_id' => $attendee->event_id]);

    return $attendee->memberships()->where('user_id', $partner->id)->firstOrFail();
}

test('a captain adds their partner, who is invited', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'name' => 'Tarik Torgaddon',
            'email' => 'tarik@example.com',
            'faction_id' => $faction->id,
        ])
        ->assertCreated();

    $partner = User::where('email', 'tarik@example.com')->firstOrFail();

    expect($attendee->fresh()->members)->toHaveCount(2)
        ->and($partner->isClaimed())->toBeFalse();

    Notification::assertSentTo($partner, EventInviteNotification::class);
});

test('a party cannot grow past the size the event competes in', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();
    $attendee->members()->attach(User::factory()->create(), ['event_id' => $event->id]);

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'email' => 'third@example.com',
            'faction_id' => $faction->id,
        ])
        ->assertUnprocessable();

    expect($attendee->fresh()->members)->toHaveCount(2);
});

test('membership stops changing when registration closes', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar(['registration_closes_at' => now()->subHour()]);

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'email' => 'tarik@example.com',
            'faction_id' => $faction->id,
        ])
        ->assertForbidden();

    expect($attendee->fresh()->members)->toHaveCount(1);
});

test('an organiser amends membership after the deadline', function () {
    Notification::fake();

    [$event, $attendee, , $faction] = teamOfOneSoFar(['registration_closes_at' => now()->subHour()]);
    $organiser = User::factory()->create();
    $event->organisers()->attach($organiser, ['role' => EventOrganiserRole::Lead->value]);

    $this->actingAs($organiser)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'name' => 'Late Replacement',
            'email' => 'late@example.com',
            'faction_id' => $faction->id,
        ])
        ->assertCreated();

    expect($attendee->fresh()->members)->toHaveCount(2);
});

test('a captain drops a partner before the deadline', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->create();
    $attendee->members()->attach($partner, ['event_id' => $event->id]);

    $this->actingAs($captain)
        ->deleteJson(route('events.attendees.members.destroy', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $partner->id,
        ]))
        ->assertSuccessful();

    expect($attendee->fresh()->members)->toHaveCount(1);
});

/**
 * A Player is named here even though they have no account of their own yet.
 * That resolves because the parameter is scoped to the Attendee, which binds
 * through the relation rather than through `User::resolveRouteBinding()`.
 */
test('a captain drops a partner who never answered their invitation', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create();
    $attendee->members()->attach($partner, ['event_id' => $event->id]);

    $this->actingAs($captain)
        ->deleteJson(route('events.attendees.members.destroy', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $partner->id,
        ]))
        ->assertSuccessful();

    expect($attendee->fresh()->members)->toHaveCount(1);
});

/**
 * Sends the partner invitation through the API and returns the plain token
 * that only the email ever sees. Requires Notification::fake().
 */
function invitePartnerAndCaptureToken(Event $event, EventAttendee $attendee, User $captain, string $email): string
{
    test()->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'name' => 'Tarik Torgaddon',
            'email' => $email,
        ])
        ->assertCreated();

    $token = null;

    Notification::assertSentTo(
        User::where('email', $email)->firstOrFail(),
        function (EventInviteNotification $notification) use (&$token): bool {
            $token = $notification->plainToken;

            return true;
        },
    );

    expect($token)->not->toBeNull();

    return $token;
}

test("a removed partner's invitation stops opening the event", function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $token = invitePartnerAndCaptureToken($event, $attendee, $captain, 'tarik@example.com');
    $partner = User::where('email', 'tarik@example.com')->firstOrFail();

    $this->actingAs($captain)
        ->deleteJson(route('events.attendees.members.destroy', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $partner->id,
        ]))
        ->assertSuccessful();

    $this->getJson(route('invites.show', ['token' => $token]))
        ->assertStatus(410)
        ->assertJsonPath('code', 'invite_revoked');
});

test('removing a partner leaves every other invitation working', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar(['attendee_size' => 3]);
    invitePartnerAndCaptureToken($event, $attendee, $captain, 'tarik@example.com');
    $teamMatesToken = invitePartnerAndCaptureToken($event, $attendee, $captain, 'saul@example.com');
    $partner = User::where('email', 'tarik@example.com')->firstOrFail();

    [$otherEvent, $otherAttendee, $otherCaptain] = teamOfOneSoFar();
    $otherEventsToken = invitePartnerAndCaptureToken($otherEvent, $otherAttendee, $otherCaptain, 'tarik@example.com');

    $this->actingAs($captain)
        ->deleteJson(route('events.attendees.members.destroy', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $partner->id,
        ]))
        ->assertSuccessful();

    $this->getJson(route('invites.show', ['token' => $teamMatesToken]))->assertSuccessful();
    $this->getJson(route('invites.show', ['token' => $otherEventsToken]))->assertSuccessful();
});

test('a removed partner keeps an invitation to enter the event on their own', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    invitePartnerAndCaptureToken($event, $attendee, $captain, 'tarik@example.com');
    $partner = User::where('email', 'tarik@example.com')->firstOrFail();

    app(SendEventInvite::class)->handle($event, 'tarik@example.com', EventInviteRole::Captain);
    $captainToken = null;
    Notification::assertSentTo($partner, function (EventInviteNotification $notification) use (&$captainToken): bool {
        if ($notification->role !== EventInviteRole::Captain) {
            return false;
        }

        $captainToken = $notification->plainToken;

        return true;
    });

    $this->actingAs($captain)
        ->deleteJson(route('events.attendees.members.destroy', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'member' => $partner->id,
        ]))
        ->assertSuccessful();

    $this->getJson(route('invites.show', ['token' => $captainToken]))
        ->assertSuccessful()
        ->assertJsonPath('data.role', 'captain');
});

function removeMemberRoute(EventAttendee $attendee, User $member): string
{
    return route('events.attendees.members.destroy', [
        'event' => $attendee->event->slug,
        'attendee' => $attendee->id,
        'member' => $member->id,
    ]);
}

test('a removed partner is told, by email whether or not they have claimed their account', function (bool $claimed) {
    Notification::fake();

    [, $attendee, $captain] = teamOfOneSoFar();
    $partner = $claimed ? User::factory()->create() : User::factory()->unclaimed()->create();
    partnerIn($attendee, $partner);

    $this->actingAs($captain)->deleteJson(removeMemberRoute($attendee, $partner))->assertSuccessful();

    Notification::assertSentTo(
        $partner,
        RemovedFromEventNotification::class,
        fn (RemovedFromEventNotification $notification, array $channels): bool => $channels === ($claimed ? ['mail', 'database'] : ['mail']),
    );
    Notification::assertNotSentTo($captain, RemovedFromEventNotification::class);
})->with(['claimed' => true, 'invited' => false]);

test('the email names whoever removed them, team mate or organiser', function (string $remover) {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar(['name' => 'London Grand Tournament']);
    $captain->update(['name' => 'Tarik Torgaddon', 'show_public_name' => true]);
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);
    $actor = $remover === 'organiser' ? organiserOf($event) : $captain;
    $actor->update(['name' => 'Garviel Loken', 'show_public_name' => true]);

    $this->actingAs($actor)->deleteJson(removeMemberRoute($attendee, $partner))->assertSuccessful();

    Notification::assertSentTo($partner, function (RemovedFromEventNotification $notification) use ($partner, $event, $actor): bool {
        $mail = $notification->toMail($partner);

        return $mail->subject === "You're no longer entered in London Grand Tournament"
            && $mail->introLines === ['Garviel Loken has removed you from Sons of Terra in London Grand Tournament.']
            && $mail->actionText === 'View the event'
            && $mail->actionUrl === Frontend::eventUrl($event)
            && $notification->toArray($partner) === [
                'type' => 'removed_from_event',
                'event_id' => $event->id,
                'actor_id' => $actor->id,
            ];
    });
})->with(['team mate', 'organiser']);

test('the remover is named as they stood at the removal, even if they leave before the email is sent', function () {
    Notification::fake();

    [$event, $attendee] = teamOfOneSoFar();
    $organiser = organiserOf($event);
    $organiser->update(['name' => 'Garviel Loken', 'show_public_name' => true]);
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    $this->actingAs($organiser)->deleteJson(removeMemberRoute($attendee, $partner))->assertSuccessful();

    $event->organisers()->detach($organiser);

    // Round-tripped as the queue would, so the mail is rendered from a fresh
    // read of the Event rather than the instance the removal used.
    Notification::assertSentTo($partner, fn (RemovedFromEventNotification $notification): bool => str_starts_with(
        unserialize(serialize($notification))->toMail($partner)->introLines[0],
        'Garviel Loken has removed you',
    ));
});

test('a player who leaves their team is not told about their own removal', function () {
    Notification::fake();

    [, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    $this->actingAs($partner)->deleteJson(removeMemberRoute($attendee, $partner))->assertSuccessful();

    Notification::assertNothingSent();
});

test('only the removed player is told, not the rest of the team', function () {
    Notification::fake();

    [, $attendee, $captain] = teamOfOneSoFar(['attendee_size' => 3]);
    $leaving = User::factory()->create();
    $staying = User::factory()->create();
    partnerIn($attendee, $leaving);
    partnerIn($attendee, $staying);

    $this->actingAs($captain)->deleteJson(removeMemberRoute($attendee, $leaving))->assertSuccessful();

    Notification::assertSentTo($leaving, RemovedFromEventNotification::class);
    Notification::assertNotSentTo([$captain, $staying], RemovedFromEventNotification::class);
});

test('a removal is announced only while the event is open or under way', function (EventStatus $status, bool $told) {
    Notification::fake();

    [$event, $attendee] = teamOfOneSoFar();
    $event->update(['status' => $status]);
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    $this->actingAs(organiserOf($event))->deleteJson(removeMemberRoute($attendee, $partner))->assertSuccessful();

    $told
        ? Notification::assertSentTo($partner, RemovedFromEventNotification::class)
        : Notification::assertNothingSent();
})->with([
    'published' => [EventStatus::Published, true],
    'active' => [EventStatus::Active, true],
    'completed' => [EventStatus::Completed, false],
]);

test('a removal from a cancelled event, made by an admin, is announced to nobody', function () {
    Notification::fake();

    [$event, $attendee] = teamOfOneSoFar();
    $event->update(['status' => EventStatus::Cancelled]);
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    // The API takes no writes to a Cancelled Event; Filament is the way in.
    app(RemoveAttendeeMember::class)->execute($attendee, $partner, User::factory()->admin()->create());

    expect($attendee->members()->whereKey($partner->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('nobody is told when the removal rolls back', function () {
    Notification::fake();

    [, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    try {
        DB::transaction(function () use ($attendee, $partner, $captain): void {
            app(RemoveAttendeeMember::class)->execute($attendee, $partner, $captain);

            throw new RuntimeException('Something after the removal failed.');
        });
    } catch (RuntimeException) {
    }

    expect($attendee->members()->whereKey($partner->id)->exists())->toBeTrue();

    Notification::assertNothingSent();
});

test('nobody is told when the removal is refused', function () {
    Notification::fake();

    [, $attendee, $captain] = teamOfOneSoFar(['registration_closes_at' => now()->subHour()]);
    $partner = User::factory()->create();
    partnerIn($attendee, $partner);

    $this->actingAs($captain)->deleteJson(removeMemberRoute($attendee, $partner))->assertForbidden();

    Notification::assertNothingSent();
});

test('a captain corrects the name and faction of a partner who has not answered', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create(['name' => 'Tarik Torgadon', 'email' => 'tarik@example.com']);
    $membership = partnerIn($attendee, $partner);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['name' => 'Tarik Torgaddon', 'faction_id' => $faction->id])
        ->assertSuccessful();

    expect($partner->fresh()->name)->toBe('Tarik Torgaddon')
        ->and($membership->fresh()->faction_id)->toBe($faction->id);
});

test('a corrected address moves the seat and kills the credential sent to the old one', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.store', ['event' => $event->slug, 'attendee' => $attendee->id]), [
            'name' => 'Tarik Torgaddon',
            'email' => 'tarik@exmaple.com',
            'faction_id' => $faction->id,
        ])
        ->assertCreated();

    $mistyped = User::where('email', 'tarik@exmaple.com')->firstOrFail();
    $membership = $attendee->fresh()->memberships->firstWhere('user_id', $mistyped->id);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['email' => 'tarik@example.com'])
        ->assertSuccessful();

    $corrected = User::where('email', 'tarik@example.com')->firstOrFail();

    // The seat travels rather than being rebuilt, so the Faction entered
    // against it survives the correction.
    expect($membership->fresh()->user_id)->toBe($corrected->id)
        ->and($membership->fresh()->faction_id)->toBe($faction->id)
        ->and($attendee->fresh()->members)->toHaveCount(2)
        ->and(EventInvite::where('user_id', $mistyped->id)->firstOrFail()->isUsable())->toBeFalse();

    Notification::assertSentTo($corrected, EventInviteNotification::class);
});

test('a partner who has claimed their account keeps their own details', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();
    $partner = User::factory()->create(['name' => 'Tarik Torgaddon']);
    $membership = partnerIn($attendee, $partner);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['name' => 'Somebody Else', 'faction_id' => $faction->id])
        ->assertForbidden();

    expect($partner->fresh()->name)->toBe('Tarik Torgaddon');
});

test('an organiser corrects the faction of a player who has claimed their account', function (string $corrector, bool $listLocked) {
    Notification::fake();

    [$event, $attendee, , $faction] = teamOfOneSoFar();
    $partner = User::factory()->create();
    $membership = partnerIn($attendee, $partner);

    // A locked list does not stop an Organiser: they are the ones who unlock
    // lists, and this is how a wrong Faction is fixed on the day.
    $membership->update(['army_list_submitted_at' => $listLocked ? now() : null]);

    $this->actingAs($corrector === 'admin' ? User::factory()->admin()->create() : coOrganiserOf($event))
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['faction_id' => $faction->id])
        ->assertSuccessful();

    expect($membership->fresh()->faction_id)->toBe($faction->id);

    Notification::assertNothingSent();
})->with(['co-organiser', 'admin'])->with(['open list' => false, 'locked list' => true]);

test('a team mate cannot change the faction of a partner who has claimed their account', function () {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();
    $partner = User::factory()->create();
    $membership = partnerIn($attendee, $partner);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['faction_id' => $faction->id])
        ->assertForbidden()
        ->assertJsonPath('message', 'That player has claimed their account, so only they can change their details.');

    expect($membership->fresh()->faction_id)->toBeNull();
});

test('an organiser cannot send the name or address of a player who has claimed their account', function (string $field) {
    Notification::fake();

    [$event, $attendee, , $faction] = teamOfOneSoFar();
    $partner = User::factory()->create(['name' => 'Tarik Torgaddon', 'email' => 'tarik@example.com']);
    $membership = partnerIn($attendee, $partner);

    // Refused on presence: even the value they already hold is not the
    // Organiser's to send.
    $this->actingAs(organiserOf($event))
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), [$field => $partner->{$field}, 'faction_id' => $faction->id])
        ->assertForbidden()
        ->assertJsonPath('message', 'That player has claimed their account, so only they can change their name and email.');

    expect($membership->fresh()->faction_id)->toBeNull();
})->with(['name', 'email']);

test('a team mate cannot change the faction of a partner whose list is locked', function (bool $clearing) {
    Notification::fake();

    [$event, $attendee, $captain, $faction] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create();
    $membership = partnerIn($attendee, $partner);
    $chosen = Faction::factory()->create(['game_system_id' => $event->game_system_id]);
    $membership->update(['faction_id' => $chosen->id, 'army_list_submitted_at' => now()]);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['faction_id' => $clearing ? null : $faction->id])
        ->assertForbidden()
        ->assertJsonPath('message', 'Their list is locked. Ask an organiser to reopen it if their Faction needs changing.');

    expect($membership->fresh()->faction_id)->toBe($chosen->id);
})->with(['changing' => false, 'clearing' => true]);

test('a team mate still corrects the name and address of a partner whose list is locked', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create(['name' => 'Tarik Torgadon', 'email' => 'tarik@exmaple.com']);
    $membership = partnerIn($attendee, $partner);
    $membership->update(['army_list_submitted_at' => now()]);

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['name' => 'Tarik Torgaddon', 'email' => 'tarik@example.com'])
        ->assertSuccessful();

    $corrected = User::where('email', 'tarik@example.com')->firstOrFail();

    expect($membership->fresh()->user_id)->toBe($corrected->id)
        ->and($corrected->name)->toBe('Tarik Torgaddon');
});

test('an organiser changes the faction of an invited player whose list is locked', function () {
    Notification::fake();

    [$event, $attendee, , $faction] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create();
    $membership = partnerIn($attendee, $partner);
    $membership->update(['army_list_submitted_at' => now()]);

    $this->actingAs(coOrganiserOf($event))
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['faction_id' => $faction->id])
        ->assertSuccessful();

    expect($membership->fresh()->faction_id)->toBe($faction->id);
});

test('an address already entered in this event is refused', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create(['email' => 'tarik@example.com']);
    $membership = partnerIn($attendee, $partner);

    $rival = User::factory()->create(['email' => 'loken@example.com']);
    EventAttendee::factory()->for($event)->withMember($rival)->create();

    $this->actingAs($captain)
        ->patchJson(route('events.attendees.members.update', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]), ['email' => 'loken@example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('email');

    expect($membership->fresh()->user_id)->toBe($partner->id);
});

test('a captain sends a waiting partner their invitation again', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create(['email' => 'tarik@example.com']);
    $membership = partnerIn($attendee, $partner);

    $this->actingAs($captain)
        ->postJson(route('events.attendees.members.invite', [
            'event' => $event->slug,
            'attendee' => $attendee->id,
            'membership' => $membership->id,
        ]))
        ->assertSuccessful();

    Notification::assertSentTo($partner, EventInviteNotification::class);
});

test('the team sees which of its players is still waiting to answer', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create();
    $attendee->members()->attach($partner, ['event_id' => $event->id]);

    $members = $this->actingAs($captain)
        ->getJson(route('events.attendees.show', ['event' => $event->slug, 'attendee' => $attendee->id]))
        ->assertSuccessful()
        ->json('data.members');

    expect(collect($members)->firstWhere('id', $captain->id)['invite_outstanding'])->toBeFalse()
        ->and(collect($members)->firstWhere('id', $partner->id)['invite_outstanding'])->toBeTrue()
        ->and(collect($members)->firstWhere('id', $partner->id)['membership_id'])->not->toBeNull();
});

test('the address an unanswered invitation went to comes back, and a claimed one does not', function () {
    Notification::fake();

    [$event, $attendee, $captain] = teamOfOneSoFar();
    $partner = User::factory()->unclaimed()->create(['email' => 'tarik@exmaple.com']);
    $attendee->members()->attach($partner, ['event_id' => $event->id]);

    $members = $this->actingAs($captain)
        ->getJson(route('events.attendees.show', ['event' => $event->slug, 'attendee' => $attendee->id]))
        ->assertSuccessful()
        ->json('data.members');

    // The Captain typed it and may have mistyped it, so it is theirs to see
    // and correct until it is answered. Their own claimed address is not sent
    // back to them, and nor is any other claimed Player's.
    expect(collect($members)->firstWhere('id', $partner->id)['email'])->toBe('tarik@exmaple.com')
        ->and(collect($members)->firstWhere('id', $captain->id))->not->toHaveKey('email');
});

test('a stranger is told nothing about who has answered', function () {
    Notification::fake();

    [$event, $attendee] = teamOfOneSoFar();

    $members = $this->actingAs(User::factory()->create())
        ->getJson(route('events.attendees.show', ['event' => $event->slug, 'attendee' => $attendee->id]))
        ->assertSuccessful()
        ->json('data.members');

    expect($members[0])->not->toHaveKey('invite_outstanding')
        ->and($members[0])->not->toHaveKey('membership_id');
});
