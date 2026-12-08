<?php

namespace App\Http\Resources\Events;

use App\Models\Event;
use App\Services\UploadStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Event
 */
class EventResource extends JsonResource
{
    private bool $withViewer = false;

    /**
     * Include what the reader may see and do at this Event.
     *
     * Opt-in rather than automatic: the listing renders many Events, and the
     * viewer block costs a query or two each.
     */
    public function withViewer(): static
    {
        $this->withViewer = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'status' => $this->status->value,
            // Sent to everyone: anybody holding a Cancelled Event's link reads
            // when it was called off and why. Null for any other Event.
            'cancelled_at' => $this->cancelled_at?->toIso8601ZuluString(),
            'cancellation_reason' => $this->cancellation_reason,
            'pairing_format' => $this->pairing_format->value,
            // The wall clock the Event is run on. Every schedule time is read
            // and written in it, so a form building a timestamp has to know it
            // — the phone's own zone is not the hall's.
            'timezone' => $this->timezone,
            'starts_at' => $this->starts_at->toIso8601ZuluString(),
            'ends_at' => $this->ends_at->toIso8601ZuluString(),
            'max_attendees' => $this->max_attendees,
            // How many Players make up one party, so a registration form knows
            // how many people to ask for.
            'attendee_size' => $this->attendee_size,
            'requires_allegiance' => $this->settings->requiresOpposedAllegiance,
            // Read only by a Random Event; sent for every Event, so the
            // Format screen can show it the moment Random is chosen.
            'avoids_rematches' => $this->settings->avoidsRematches,
            'registration_mode' => $this->registration_mode->value,
            'registration_closes_at' => $this->registration_closes_at?->toIso8601ZuluString(),
            // Present only where the caller counted, so the listing does not
            // pay for a count nobody reads.
            'attendees_count' => $this->whenCounted('attendees'),
            'is_full' => $this->isFull(),
            'venue' => [
                'name' => $this->venue_name,
                'address' => $this->venue_address,
                'city' => $this->venue_city,
                'country' => $this->venue_country?->value,
            ],
            // Null until an Organiser uploads one, which is what returns the
            // header to the flat surface it is built to sit on.
            'banner' => $this->banner_path === null ? null : [
                'large' => UploadStorage::url($this->banner_path),
                'small' => UploadStorage::url($this->banner_small_path ?? $this->banner_path),
            ],
            // The Event Colour, or null for the platform's. The client builds
            // the scale it paints with from this one value.
            'colour' => $this->colour,
            'game_system' => GameSystemResource::make($this->whenLoaded('gameSystem')),
            'documents' => EventDocumentResource::collection($this->whenLoaded('documents')),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
            ...($this->withViewer ? [
                'viewer' => EventViewer::for($this->resource, $request->user('sanctum')),
                // Whether a Schedule block now holds the timezone in place, so
                // Settings can say so before an Organiser tries. On the single
                // Event only, where it costs one query, never on a listing.
                'timezone_is_fixed' => $this->resource->hasSchedule(),
                // Whether a paired Round now holds the pairing format in
                // place, so the Format screen can say so before an Organiser
                // tries. Single Event only, where it costs one query.
                'pairing_format_is_fixed' => $this->resource->hasRounds(),
                // How many Rounds the Event will run, null while that is not
                // known: open-ended Swiss, or a Round Robin with no round
                // count before Round 1 has fixed its field. Single Event only,
                // as it can count.
                'round_count' => $this->resource->plannedRoundCount(),
                // Whether anyone allowed in could enter now, so the Event
                // screen names an Invite as the reason only where it is the
                // reason. Single Event only: the field check is a query.
                'is_taking_entries' => $this->resource->isTakingEntries(),
            ] : []),
        ];
    }
}
