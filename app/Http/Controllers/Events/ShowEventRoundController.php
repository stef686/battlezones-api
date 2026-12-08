<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Resources\Events\RoundDetailResource;
use App\Models\Event;
use App\Models\Round;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
class ShowEventRoundController extends Controller
{
    #[Endpoint('Show Event Round', 'Round detail with games for an event. Before the Event is Active or Completed, only its Organisers can read its Rounds; anyone else gets a 404. Draft rounds are visible to Organisers only.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[UrlParam('id', 'integer', 'The id of the round.', example: 1)]
    #[Response(['data' => [
        'id' => 4,
        'number' => 2,
        'name' => 'Round 2',
        'status' => 'live',
        'score_types' => [['slug' => 'match-points', 'name' => 'Match Points', 'abbreviation' => 'MP', 'is_primary' => false, 'is_derived' => true], ['slug' => 'victory-points', 'name' => 'Victory Points', 'abbreviation' => 'VP', 'is_primary' => true, 'is_derived' => false]],
        'games' => [[
            'id' => 18,
            'table_number' => 5,
            'is_bye' => false,
            'is_rematch' => false,
            'result' => ['submitted_at' => null, 'is_flagged' => false],
            'attendees' => [[
                'id' => 9,
                'name' => 'Ada and Grace',
                'is_winner' => true,
                'allegiance' => 'loyalist',
                'standing' => ['position' => 1, 'is_shared' => false],
                'members' => [['id' => 12, 'name' => 'Ada Lovelace', 'faction' => ['id' => 3, 'name' => 'Sons of Horus'], 'army_list_locked' => true]],
                'scores' => ['match-points' => 3, 'victory-points' => 85],
            ]],
        ]],
    ]])]
    #[ResponseField('data.games[].attendees[].standing', 'object', 'Where this Attendee stands: `position`, and `is_shared` where another Attendee holds it too. Sent only to Organisers, only on a Swiss Draft after Round 1, whether or not the Standings are public; absent otherwise.', required: false)]
    public function __invoke(Request $request, Event $event, Round $round): RoundDetailResource
    {
        abort_unless($event->hasRoundsVisibleTo($request->user('sanctum')), 404);
        abort_if($round->isDraft() && ! $event->isOrganisedBy($request->user('sanctum')), 404);

        $round->loadDetail();

        return RoundDetailResource::make($round);
    }
}
