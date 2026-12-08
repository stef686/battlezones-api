<?php

namespace App\Actions\Events;

use App\Enums\Allegiance;
use App\Exceptions\EventIsFull;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Registers a party for an Event.
 *
 * Every Player named is a member from the moment the Captain submits the form,
 * whether or not they have an account: the ones who do not are invited, which
 * creates the unclaimed account the membership hangs off. A team is therefore
 * complete and pairable the day it registers rather than the day its last
 * member reads their email.
 */
class RegisterAttendee
{
    public function __construct(private readonly EnrolPlayer $enrolPlayer) {}

    /**
     * The Event's row is locked before anything else, as pairing locks it
     * before it inserts Round 1. Otherwise an entry holding the gap where
     * Round 1 will go (`ensureFieldIsOpen()`) and waiting on the Event row for
     * its foreign key could deadlock against a first pairing holding the Event
     * row and waiting on that gap. It also serialises entries, so the place
     * count below cannot be read by two of them at once.
     *
     * @param  list<array{name?: string|null, email: string, faction_id?: int|null, army_list?: string|null}>  $players
     */
    public function handle(
        Event $event,
        array $players,
        User $registeredBy,
        ?string $name = null,
        ?Allegiance $allegiance = null,
    ): EventAttendee {
        $event->ensureTakesEntries();

        return DB::transaction(function () use ($event, $players, $registeredBy, $name, $allegiance): EventAttendee {
            Event::query()->whereKey($event->getKey())->lockForUpdate()->first();

            // Read again here for the same reason as the place count: Round 1
            // may have gone Live since the policy let this request through.
            // It takes Round 1's row lock, so publishing waits for this entry
            // and then refuses a Round 1 that leaves it out.
            $event->ensureFieldIsOpen();

            // Inside the transaction and counted fresh: the policy check that
            // let this request through happened before the last place may have
            // gone, and an over-full Event cannot be paired. Organisers are
            // exempt here as they are in the policy — squeezing in a straggler
            // on the day is part of running an event.
            if (! $event->isOrganisedBy($registeredBy) && $event->fresh()?->isFull() === true) {
                throw EventIsFull::for($event);
            }

            $attendee = $event->attendees()->create([
                'name' => $name,
                'allegiance' => $allegiance,
            ]);

            foreach ($players as $player) {
                $this->enrolPlayer->handle($attendee, $player, $registeredBy);
            }

            return $attendee;
        });
    }
}
