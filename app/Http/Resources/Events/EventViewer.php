<?php

namespace App\Http\Resources\Events;

use App\Actions\Events\CancelEvent;
use App\Actions\Events\UnpublishEvent;
use App\Enums\EventOrganiserRole;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * What the Player reading an Event may see and do there.
 *
 * The SPA asks "am I an Organiser here?" and "which Attendee am I?" on every
 * Event screen. Answering it in the Event response costs nothing extra on
 * venue wifi and stops Organiser-only controls flashing in a round-trip late.
 *
 * Permissions come from the policies rather than a second copy of the rules,
 * so a change to who may register or appoint Organisers cannot leave the
 * screen and the endpoint disagreeing.
 */
class EventViewer
{
    /**
     * Null for an anonymous reader: there is no viewer to describe.
     *
     * @return array<string, mixed>|null
     */
    public static function for(Event $event, ?User $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        $attendee = self::attendeeFor($event, $user);
        $roles = $event->organisers()->whereKey($user->getKey())->pluck('role');

        return [
            'is_organiser' => $roles->isNotEmpty(),
            'is_lead_organiser' => $roles->contains(EventOrganiserRole::Lead->value),
            'is_attendee' => $attendee instanceof EventAttendee,
            'attendee_id' => $attendee?->getKey(),
            'permissions' => self::permissionsFor($event, $user),
        ];
    }

    /**
     * Each permission is asked lazily, so a Cancelled Event — where every one
     * is false, because nothing in it can change (RefuseWritesToCancelledEvent)
     * — answers without asking a policy or touching the database. The screens
     * then hide their controls rather than offer ones the API would refuse.
     *
     * @return array<string, bool>
     */
    private static function permissionsFor(Event $event, User $user): array
    {
        $gate = Gate::forUser($user);

        $permissions = [
            'organise' => fn (): bool => $gate->allows('organise', $event),
            'register' => fn (): bool => $gate->allows('register', $event),
            'manage_organisers' => fn (): bool => $gate->allows('manageOrganisers', $event),
            'publish' => fn (): bool => $gate->allows('publish', $event),
            // Whether the Event can go back to Draft right now, not merely
            // whether this reader is the one who may: Settings offers the
            // control only where the endpoint would take it. The policy is
            // asked first, so nobody else pays for the entry lookups.
            'unpublish' => fn (): bool => $gate->allows('unpublish', $event)
                && app(UnpublishEvent::class)->allows($event),
            // The same fold: true only where the endpoint would accept it.
            'cancel' => fn (): bool => $gate->allows('cancel', $event)
                && CancelEvent::allows($event),
        ];

        $isFrozen = $event->status === EventStatus::Cancelled;

        return array_map(fn (Closure $allows): bool => ! $isFrozen && $allows(), $permissions);
    }

    /**
     * The party this Player is competing as, in this Event.
     */
    private static function attendeeFor(Event $event, User $user): ?EventAttendee
    {
        return $event->attendees()
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->getKey()))
            ->first();
    }
}
