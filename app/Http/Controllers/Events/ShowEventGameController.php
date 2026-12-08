<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Resources\Events\GameDetailResource;
use App\Models\Event;
use App\Models\Game;
use Illuminate\Http\Request;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
class ShowEventGameController extends Controller
{
    #[Endpoint('Show Event Game', 'Game detail with full score breakdown and army lists. Before the Event is Active or Completed, only its Organisers can read its Games; anyone else gets a 404. Games in a Draft round are visible to Organisers only. An Organiser is also sent `result.flag`, the open flag\'s reason, who raised it and when, or null; nobody else gets the key.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[UrlParam('id', 'integer', 'The id of the game.', example: 1)]
    #[Response(['data' => [
        'id' => 18,
        'table_number' => 5,
        'is_bye' => false,
        'round' => ['id' => 4, 'number' => 2, 'name' => 'Round 2', 'status' => 'live'],
        'score_types' => [['slug' => 'match-points', 'name' => 'Match Points', 'abbreviation' => 'MP', 'is_primary' => false, 'is_derived' => true], ['slug' => 'victory-points', 'name' => 'Victory Points', 'abbreviation' => 'VP', 'is_primary' => true, 'is_derived' => false]],
        'result' => [
            'submitted_at' => '2026-09-12T14:05:00+00:00',
            'submitted_by' => ['id' => 12, 'name' => 'Ada Lovelace'],
            'edited_at' => null,
            'edited_by' => null,
            'is_flagged' => true,
            'flag' => ['reason' => 'The scores went in the wrong way round.', 'flagged_by' => ['id' => 14, 'name' => 'Alan Turing'], 'flagged_at' => '2026-09-12T14:20:00+00:00'],
        ],
        'advancing' => ['attendee_id' => 9, 'needs_choice' => false, 'is_choice_open' => false],
        'attendees' => [[
            'id' => 9,
            'name' => 'Ada and Grace',
            'is_winner' => true,
            'members' => [['id' => 12, 'name' => 'Ada Lovelace', 'faction' => ['id' => 3, 'name' => 'Sons of Horus'], 'army_list_locked' => true, 'army_list' => 'Legion Tactical Squad, 10 models...']],
            'scores' => ['match-points' => 3, 'victory-points' => 85],
        ]],
    ]])]
    #[ResponseField('data.advancing', 'object', 'Who goes through from a Knockout Game. Null in any other format.', nullable: true)]
    #[ResponseField('data.advancing.attendee_id', 'integer', 'The Attendee who goes through: the ranked winner, or the one an Organiser named from a level Game. Null while a level Game awaits that choice.', nullable: true)]
    #[ResponseField('data.advancing.needs_choice', 'boolean', 'Whether the Game is played and level on every ranked Score Type, so an Organiser names who goes through.')]
    #[ResponseField('data.advancing.is_choice_open', 'boolean', 'Whether that choice can still be made or changed: true until the next Round is Live or has results, a Draft one being paired again to follow a change.')]
    public function __invoke(Request $request, Event $event, Game $game): GameDetailResource
    {
        $viewer = $request->user('sanctum');

        // A Game hangs off a Round, so it follows the Round rule, which is
        // narrower than the Event's own: a Published Event is public, but its
        // pairings are not until it is under way.
        abort_unless($event->hasRoundsVisibleTo($viewer), 404);

        $game->load(GameDetailResource::RELATIONS);

        abort_unless($game->round->event_id === $event->id, 404);
        abort_if($game->round->isDraft() && ! $event->isOrganisedBy($viewer), 404);

        return GameDetailResource::make($game);
    }
}
