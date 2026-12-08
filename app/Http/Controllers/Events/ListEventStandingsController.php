<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\ListEventStandingsRequest;
use App\Http\Resources\Events\EventStandingResource;
use App\Models\Event;
use App\Models\EventScoreType;
use App\Queries\EventStandingsQuery;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
class ListEventStandingsController extends Controller
{
    #[Endpoint('List Event Standings', 'Paginated standings for an event, computed from Games. A Draft Event answers 404 to everyone but its Organisers. Ranked on Match Points then Victory Points, with tied Attendees sharing a position. Sorting by a Score Type changes the order of the list but never the reported position. Movement is places gained since the round before the one being played, computed the same way; it is null until two rounds have been scored. A Knockout ranks on how far each Attendee got instead: those still in share the top, then everyone else by the Round they were Eliminated in, latest first, sharing a position with no tiebreak; a Dropped Attendee is Eliminated in the Round they would next have played. Totals are still sent, but rank nothing there.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[Response(['data' => [[
        'id' => 9,
        'position' => 1,
        'movement' => 2,
        'eliminated_in_round' => null,
        'attendee' => [
            'id' => 9,
            'name' => 'Ada and Grace',
            'avatar' => null,
            'dropped_at' => null,
            'members' => [[
                'id' => 12,
                'name' => 'Ada Lovelace',
                'faction' => ['id' => 3, 'name' => 'Sons of Horus'],
                'army_list_locked' => true,
                'clubs' => [['id' => 2, 'name' => 'The Ordo Ludi']],
            ]],
        ],
        'scores' => [[
            'value' => 6,
            'score_type' => ['id' => 1, 'name' => 'Match Points', 'abbreviation' => 'MP', 'slug' => 'match-points', 'sort_direction' => 'desc'],
        ]],
    ]]])]
    #[ResponseField('data[].eliminated_in_round', 'integer', 'The Knockout Round this Attendee went out in. Null while still in, and in every other format.', nullable: true)]
    public function __invoke(ListEventStandingsRequest $request, Event $event): AnonymousResourceCollection
    {
        abort_unless($event->isVisibleTo($request->user('sanctum')), 404);
        abort_unless($event->settings->standingsVisible, 404);

        $sortBy = null;

        if ($request->filled('sort_by')) {
            $sortBy = $event->scoreTypes()->where('slug', $request->string('sort_by'))->first();

            abort_unless($sortBy instanceof EventScoreType, 422);
        }

        $standings = EventStandingsQuery::forEvent($event)
            ->search($request->string('search')->toString() ?: null)
            ->sortBy($sortBy)
            ->paginate();

        return EventStandingResource::collection($standings);
    }
}
