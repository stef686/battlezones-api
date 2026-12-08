<?php

namespace App\Actions\Events;

use App\Enums\EventInviteRole;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\EventAttendeeMembership;
use App\Models\EventInvite;
use App\Models\User;
use App\Notifications\Events\EventCancelledNotification;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Call a Published or Active Event off, saying why if the Lead wants to.
 *
 * Final: there is no un-cancel for Organisers, and an admin puts a mistaken
 * one right in Filament. Never a Draft, which nobody else has seen and which
 * cancelling would expose; nor a Completed Event, whose result stands.
 *
 * Every Poll not already closed is closed in the same transaction, by setting
 * `closes_at` rather than asking the status, so `isOpen()` and `isOpenFor()`
 * read closed with no Cancelled case of their own. That takes in a Poll open
 * now, one scheduled to open later, and a Favourite Opponent Poll, which opens
 * to each team as it finishes with no `opens_at` at all. Ballots cast stay,
 * and nothing is opened: a Poll never opened stays without an `opens_at`.
 *
 * Everyone with a stake in it is told, after commit, by EventCancelledNotification.
 *
 * The write is conditional on the row still being Published or Active, which
 * is the whole race guard: two cancels racing, or a cancel racing an
 * unpublish, both pass on the model they read, and only one may land. The
 * loser is told what the winner left it.
 */
class CancelEvent
{
    /**
     * The statuses an Event can be called off from.
     *
     * @var list<EventStatus>
     */
    private const CANCELLABLE = [EventStatus::Published, EventStatus::Active];

    /**
     * Whether this Event could be cancelled right now. The single Event's
     * viewer block asks this, so Settings offers the control only where the
     * endpoint would accept it.
     */
    public static function allows(Event $event): bool
    {
        return in_array($event->status, self::CANCELLABLE, true);
    }

    /**
     * @throws ValidationException
     */
    public function execute(Event $event, User $cancelledBy, ?string $reason = null): void
    {
        $cancelled = DB::transaction(function () use ($event, $cancelledBy, $reason): int {
            $now = now();

            $cancelled = Event::query()
                ->whereKey($event->getKey())
                ->whereIn('status', self::CANCELLABLE)
                ->update([
                    'status' => EventStatus::Cancelled,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $reason,
                ]);

            if ($cancelled > 0) {
                $event->polls()
                    ->where(fn (Builder $query) => $query->whereNull('closes_at')->orWhere('closes_at', '>', $now))
                    ->update(['closes_at' => $now]);

                $toTell = $this->peopleToTell($event, $cancelledBy, $now);

                $notification = EventCancelledNotification::cancelledBy($event->refresh(), $cancelledBy);

                DB::afterCommit(fn () => Notification::send($toTell, $notification));
            }

            return $cancelled;
        });

        if ($cancelled === 0) {
            $event->refresh();

            throw ValidationException::withMessages(['status' => self::refusalFor($event->status)]);
        }
    }

    /**
     * Everyone with a stake in the Event, once each, never the canceller:
     * every Player of every Attendee (Dropped ones included), every
     * Organiser, and every holder of an unexpired Captain Invite, who was
     * asked in and may not have entered yet.
     *
     * A Captain Invite counts while it has not expired, revoked or not: claiming
     * an account revokes it, and a claimed Captain was still asked in. A Player
     * removed from their Attendee keeps theirs (RemoveAttendeeMember leaves it,
     * so they can still enter on their own), and so keeps a stake and is told.
     *
     * @return Collection<int, User>
     */
    private function peopleToTell(Event $event, User $cancelledBy, CarbonInterface $now): Collection
    {
        $eventId = $event->getKey();

        return User::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', EventAttendeeMembership::query()->where('event_id', $eventId)->select('user_id'))
                ->orWhereIn('id', DB::table('event_organisers')->where('event_id', $eventId)->select('user_id'))
                ->orWhereIn('id', EventInvite::query()
                    ->where('event_id', $eventId)
                    ->where('role', EventInviteRole::Captain)
                    ->where('expires_at', '>', $now)
                    ->select('user_id')))
            ->whereKeyNot($cancelledBy->getKey())
            ->get();
    }

    private static function refusalFor(EventStatus $status): string
    {
        return match ($status) {
            EventStatus::Draft => 'A draft has not been published, so there is nothing to cancel. Delete it or leave it unpublished.',
            EventStatus::Completed => 'This event has already finished, so it cannot be cancelled.',
            default => 'This event has already been cancelled.',
        };
    }
}
