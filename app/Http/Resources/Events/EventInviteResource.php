<?php

namespace App\Http\Resources\Events;

use App\Models\EventInvite;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EventInvite
 */
class EventInviteResource extends JsonResource
{
    /**
     * `sent_at` is when the Invite last went out: sending again renews the one
     * Invite in place, so it is the latest send, not the first.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EventInvite $invite */
        $invite = $this->resource;

        return [
            'id' => $invite->id,
            'role' => $invite->role->value,
            'email' => $invite->user->email,
            'name' => $invite->user->name,
            'is_claimed' => $invite->user->isClaimed(),
            'attendee_id' => $invite->event_attendee_id,
            'event' => $this->whenLoaded('event', fn (): array => [
                'slug' => $invite->event->slug,
                'name' => $invite->event->name,
                'starts_at' => $invite->event->starts_at,
                'ends_at' => $invite->event->ends_at,
            ]),
            'sent_at' => $invite->updated_at?->toIso8601ZuluString(),
            'expires_at' => $invite->expires_at,
            'has_expired' => $invite->hasExpired(),
            'revoked_at' => $invite->revoked_at,
        ];
    }
}
