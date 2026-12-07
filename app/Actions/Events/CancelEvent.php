<?php

namespace App\Actions\Events;

use App\Enums\EventStatus;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Call a Published or Active Event off, saying why if the Lead wants to.
 *
 * Final: there is no un-cancel for Organisers, and an admin puts a mistaken
 * one right in Filament. Never a Draft, which nobody else has seen and which
 * cancelling would expose; nor a Completed Event, whose result stands.
 *
 * Any Poll open at that moment is closed in the same write, so no screen
 * shows a vote open on an Event that takes no Ballots.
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
    public function execute(Event $event, ?string $reason = null): void
    {
        $cancelled = DB::transaction(function () use ($event, $reason): int {
            $now = now();

            $cancelled = Event::query()
                ->whereKey($event->getKey())
                ->whereIn('status', self::CANCELLABLE)
                ->update([
                    'status' => EventStatus::Cancelled,
                    'cancelled_at' => $now,
                    'cancellation_reason' => $reason,
                ]);

            // Closed by the clock rather than by the status, so isOpen() and
            // isOpenFor() read closed with no Cancelled case of their own.
            // Ballots cast stay; a Poll never opened stays unopened.
            if ($cancelled > 0) {
                $event->polls()->open()->update(['closes_at' => $now]);
            }

            return $cancelled;
        });

        $event->refresh();

        if ($cancelled === 0) {
            throw ValidationException::withMessages(['status' => self::refusalFor($event->status)]);
        }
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
