<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\UpdateEventRequest;
use App\Http\Resources\Events\EventResource;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\ResponseFromApiResource;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class UpdateEventController extends Controller
{
    #[Endpoint('Edit an Event', 'Organisers only. Moving the dates leaves every Schedule block where it is: blocks store absolute times, and a venue change usually affects one day rather than all of them. A new pairing format clears the settings it cannot hold.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[ResponseFromApiResource(EventResource::class, model: Event::class)]
    public function __invoke(UpdateEventRequest $request, Event $event): EventResource
    {
        DB::transaction(function () use ($request, $event): void {
            // The settings are one JSON column, written whole. Read afresh
            // under the Event's row lock, so a setting another write changed
            // since this request bound the Event is kept, not written back
            // over, whether this sets one or a new format clears some.
            $locked = Event::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $event->settings = $locked->settings;
            $event->syncOriginalAttribute('settings');

            $event->fill($request->eventAttributes());

            if ($request->settingsChanges() !== []) {
                $event->settings = $event->settings->with($request->settingsChanges());
            }

            if ($event->isDirty('pairing_format')) {
                $this->ensureNoRoundUnderTheOldFormat($event);
            }

            $event->save();
        });

        $event->load(['gameSystem', 'documents']);
        $event->loadCount('attendees');

        return EventResource::make($event)->withViewer();
    }

    /**
     * The request refused the format once a Round existed, but a first Round
     * could be paired between that check and this write. Pairing takes the
     * Event's row lock before reading the format, so asking again under that
     * lock, which the caller holds, means one of the two sees the other.
     *
     * @throws ValidationException
     */
    private function ensureNoRoundUnderTheOldFormat(Event $event): void
    {
        if ($event->hasRounds()) {
            throw ValidationException::withMessages(['pairing_format' => UpdateEventRequest::PAIRING_FORMAT_FIXED]);
        }
    }
}
