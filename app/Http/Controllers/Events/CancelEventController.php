<?php

namespace App\Http\Controllers\Events;

use App\Actions\Events\CancelEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\CancelEventRequest;
use App\Http\Resources\Events\EventResource;
use App\Models\Event;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\ResponseFromApiResource;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class CancelEventController extends Controller
{
    public function __construct(private CancelEvent $cancelEvent) {}

    #[Endpoint('Cancel an Event', 'Lead Organiser only. Calls a Published or Active Event off, with an optional reason. Final: there is no un-cancel. The Event leaves the public listing but stays readable by link, with its Live Rounds and Standings. Refused with 422 for a Draft, a Completed or an already Cancelled Event.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[ResponseFromApiResource(EventResource::class, model: Event::class)]
    public function __invoke(CancelEventRequest $request, Event $event): EventResource
    {
        $this->cancelEvent->execute($event, $request->user(), $request->reason());

        $event->load(['gameSystem', 'documents']);
        $event->loadCount('attendees');

        return EventResource::make($event)->withViewer();
    }
}
