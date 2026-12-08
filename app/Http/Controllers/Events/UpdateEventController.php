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
            $event->fill($request->validated());

            if ($event->isDirty('pairing_format')) {
                $this->ensureNoRoundUnderTheOldFormat($event);

                $event->settings = $event->settings->fitFor($event->pairing_format);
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
     * Event's row lock before reading the format, so taking it here and
     * asking again means one of the two sees the other.
     *
     * @throws ValidationException
     */
    private function ensureNoRoundUnderTheOldFormat(Event $event): void
    {
        Event::query()->whereKey($event->getKey())->lockForUpdate()->first();

        if ($event->hasRounds()) {
            throw ValidationException::withMessages(['pairing_format' => UpdateEventRequest::PAIRING_FORMAT_FIXED]);
        }
    }
}
