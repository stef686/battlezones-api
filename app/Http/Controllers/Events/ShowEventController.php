<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Resources\Events\EventResource;
use App\Models\Event;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;

#[Group('Events', 'APIs for Events')]
class ShowEventController extends Controller
{
    #[Endpoint('Show Event', 'Get an event by slug. A Draft event is found only by its Organisers; anyone else gets a 404. A Cancelled event is read by anyone holding its slug, with when and why it was cancelled.')]
    #[Response(['data' => [
        'id' => 1,
        'name' => 'London Grand Tournament',
        'slug' => 'london-grand-tournament',
        'description' => 'A two-day Horus Heresy doubles event.',
        'status' => 'published',
        'pairing_format' => 'swiss',
        'starts_at' => '2026-09-12T09:00:00Z',
        'ends_at' => '2026-09-13T18:00:00Z',
        'max_attendees' => 32,
        'attendee_size' => 2,
        'requires_allegiance' => true,
        'registration_closes_at' => '2026-09-05T23:59:00Z',
        'attendees_count' => 18,
        'is_full' => false,
        'venue' => [
            'name' => 'The Hall',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'GB',
        ],
        'game_system' => ['id' => 1, 'name' => 'Horus Heresy', 'slug' => 'horus-heresy'],
        'documents' => [],
        'created_at' => '2026-06-01T10:00:00Z',
        'updated_at' => '2026-06-01T10:00:00Z',
        'viewer' => [
            'is_organiser' => true,
            'is_lead_organiser' => false,
            'is_attendee' => true,
            'attendee_id' => 9,
            'permissions' => [
                'organise' => true,
                'register' => false,
                'manage_organisers' => false,
                'publish' => false,
            ],
        ],
        'timezone_is_fixed' => true,
        'round_count' => 5,
    ]])]
    #[ResponseField('data.attendee_size', 'integer', 'How many Players make up one party. Two for a doubles Event.')]
    #[ResponseField('data.requires_allegiance', 'boolean', 'Whether a party must declare a side, because this Event pairs across the divide.')]
    #[ResponseField('data.attendees_count', 'integer', 'How many parties have entered. Present where the caller counted them.')]
    #[ResponseField('data.is_full', 'boolean', 'Whether every place has been taken. A null limit is no limit.')]
    #[ResponseField('data.round_count', 'integer', 'How many Rounds the Event will run. A Knockout derives it from its field: the one Round 1 placed, or the entries so far before then. Null while not known: an open-ended Swiss Event, a Round Robin with no round count before Round 1 has fixed its field, or a Knockout with fewer than two entries.', nullable: true)]
    #[ResponseField('data.timezone_is_fixed', 'boolean', 'Whether the Event has a Schedule block, which fixes its timezone: every block\'s day is read in it.')]
    #[ResponseField('data.viewer', 'object', 'What the reader may see and do at this Event. Null for an anonymous request.', nullable: true)]
    #[ResponseField('data.viewer.is_organiser', 'boolean', 'Whether the reader runs this Event.')]
    #[ResponseField('data.viewer.is_lead_organiser', 'boolean', 'Whether the reader leads it, and so may appoint Organisers.')]
    #[ResponseField('data.viewer.is_attendee', 'boolean', 'Whether the reader is competing here.')]
    #[ResponseField('data.viewer.attendee_id', 'integer', 'The party the reader competes as, if any.', nullable: true)]
    #[ResponseField('data.viewer.permissions.organise', 'boolean', 'Publish Rounds, correct results, open Polls, read tallies.')]
    #[ResponseField('data.viewer.permissions.register', 'boolean', 'Enter the Event.')]
    #[ResponseField('data.viewer.permissions.manage_organisers', 'boolean', 'Appoint and remove Organisers.')]
    #[ResponseField('data.viewer.permissions.publish', 'boolean', 'Take a Draft to Published. The Lead Organiser\'s alone.')]
    public function __invoke(Request $request, Event $event): EventResource
    {
        abort_unless($event->isVisibleTo($request->user('sanctum')), 404);

        $event->load(['gameSystem', 'documents']);
        $event->loadCount('attendees');

        return EventResource::make($event)->withViewer();
    }
}
