<?php

use App\Actions\Events\CancelEvent;
use App\Actions\Events\SendEventInvite;
use App\Enums\EventInviteRole;
use App\Enums\EventStatus;
use App\Enums\NotificationType;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventInvite;
use App\Models\User;
use App\Notifications\Events\EventCancelledNotification;
use App\Services\Frontend;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An Event with someone in every seat that has a stake in it.
 *
 * @return array{event: Event, lead: User, coOrganiser: User, player: User, partner: User, dropped: User, captain: User, stranger: User}
 */
function eventWithEveryStake(): array
{
    $event = Event::factory()->published()->create(['name' => 'London Grand Tournament', 'attendee_size' => 2]);
    $lead = organiserOf($event);
    $coOrganiser = coOrganiserOf($event);

    $player = User::factory()->create();
    $partner = User::factory()->unclaimed()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($player)->create();
    $attendee->members()->attach($partner, ['event_id' => $event->id]);

    $dropped = User::factory()->create();
    EventAttendee::factory()->for($event)->withMember($dropped)->create(['dropped_at' => now()]);

    Notification::fake();
    $captain = app(SendEventInvite::class)->handle($event, 'captain@example.com', EventInviteRole::Captain)->user;

    return [
        'event' => $event,
        'lead' => $lead,
        'coOrganiser' => $coOrganiser,
        'player' => $player,
        'partner' => $partner,
        'dropped' => $dropped,
        'captain' => $captain,
        'stranger' => User::factory()->create(),
    ];
}

test('cancelling tells every player, dropped ones included, every other organiser and every captain still invited', function () {
    $world = eventWithEveryStake();

    $this->actingAs($world['lead'])
        ->postJson(route('events.cancel', $world['event']), ['reason' => 'The venue flooded.'])
        ->assertSuccessful();

    foreach (['coOrganiser', 'player', 'partner', 'dropped', 'captain'] as $who) {
        Notification::assertSentToTimes($world[$who], EventCancelledNotification::class, 1);
    }

    Notification::assertNotSentTo($world['lead'], EventCancelledNotification::class);
    Notification::assertNotSentTo($world['stranger'], EventCancelledNotification::class);
});

test('a claimed player is told by email and in the app, an unclaimed one by email alone', function () {
    $world = eventWithEveryStake();

    app(CancelEvent::class)->execute($world['event'], $world['lead']);

    Notification::assertSentTo($world['player'], EventCancelledNotification::class, fn ($notification, array $channels): bool => $channels === ['mail', 'database']);
    Notification::assertSentTo($world['partner'], EventCancelledNotification::class, fn ($notification, array $channels): bool => $channels === ['mail']);
});

test('the email names the lead, quotes the reason and links to the event; the app entry carries only ids', function () {
    $world = eventWithEveryStake();
    $world['lead']->update(['name' => 'Rogal Dorn', 'show_public_name' => true]);

    app(CancelEvent::class)->execute($world['event'], $world['lead'], 'The venue flooded.');

    Notification::assertSentTo($world['player'], function (EventCancelledNotification $notification) use ($world): bool {
        $mail = $notification->toMail($world['player']);

        return $mail->subject === 'London Grand Tournament has been cancelled'
            && $mail->introLines === ['Rogal Dorn has cancelled London Grand Tournament.', '“The venue flooded\\.”']
            && $mail->actionText === 'View the event'
            && $mail->actionUrl === Frontend::url('/events/'.$world['event']->slug)
            && $notification->toArray($world['player']) === [
                'type' => 'event_cancelled',
                'event_id' => $world['event']->id,
                'actor_id' => $world['lead']->id,
            ];
    });

    expect(NotificationType::tryFrom('event_cancelled'))->toBeNull();
});

test('without a reason the email says only who cancelled', function () {
    $world = eventWithEveryStake();

    app(CancelEvent::class)->execute($world['event'], $world['lead']);

    Notification::assertSentTo($world['player'], fn (EventCancelledNotification $notification): bool => count($notification->toMail($world['player'])->introLines) === 1);
});

test('a platform admin who cancels is not named, and the lead is told like everyone else', function () {
    $world = eventWithEveryStake();
    $admin = User::factory()->admin()->create(['name' => 'Malcador']);

    app(CancelEvent::class)->execute($world['event'], $admin);

    Notification::assertSentTo($world['player'], fn (EventCancelledNotification $notification): bool => $notification->toMail($world['player'])->introLines
        === ['An organiser has cancelled London Grand Tournament.']);
    Notification::assertSentToTimes($world['lead'], EventCancelledNotification::class, 1);
    Notification::assertNotSentTo($admin, EventCancelledNotification::class);
});

test('names and a reason typed as markdown reach the email as plain text', function () {
    $world = eventWithEveryStake();
    $world['event']->update(['name' => '# Big *Event*']);

    app(CancelEvent::class)->execute($world['event'], $world['lead'], '[Claim your refund](https://evil.example)');

    Notification::assertSentTo($world['player'], function (EventCancelledNotification $notification) use ($world): bool {
        $html = (string) $notification->toMail($world['player'])->render();

        return ! str_contains($html, 'href="https://evil.example"')
            && str_contains($html, '[Claim your refund](https://evil.example)')
            && str_contains($html, '# Big *Event*')
            && ! str_contains($html, '<em>Event</em>');
    });
});

test('a captain whose invite has expired is not told', function () {
    $world = eventWithEveryStake();
    EventInvite::query()->where('user_id', $world['captain']->id)->update(['expires_at' => now()->subMinute()]);

    app(CancelEvent::class)->execute($world['event'], $world['lead']);

    Notification::assertNotSentTo($world['captain'], EventCancelledNotification::class);
});

test('a player who also organises, or holds an invite too, is told once', function () {
    $world = eventWithEveryStake();
    $world['event']->organisers()->attach($world['player'], ['role' => 'organiser']);

    app(CancelEvent::class)->execute($world['event'], $world['lead']);

    Notification::assertSentToTimes($world['player'], EventCancelledNotification::class, 1);
});

test('a cancel that lands nothing tells nobody', function () {
    $world = eventWithEveryStake();
    $world['event']->update(['status' => EventStatus::Completed]);

    expect(fn () => app(CancelEvent::class)->execute($world['event'], $world['lead']))->toThrow(ValidationException::class);

    Notification::assertNotSentTo($world['player'], EventCancelledNotification::class);
});

test('an invite still opens the cancelled event after the cancel', function () {
    $world = eventWithEveryStake();
    $plainToken = Str::random(64);
    EventInvite::query()->where('user_id', $world['captain']->id)->update(['token' => EventInvite::hashToken($plainToken)]);

    app(CancelEvent::class)->execute($world['event'], $world['lead']);

    $this->getJson(route('invites.show', ['token' => $plainToken]))
        ->assertSuccessful();
    expect(EventInvite::query()->where('user_id', $world['captain']->id)->sole()->revoked_at)->toBeNull();
});
