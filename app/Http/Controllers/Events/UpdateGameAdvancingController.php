<?php

namespace App\Http\Controllers\Events;

use App\Actions\Events\NameAdvancingAttendee;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\UpdateGameAdvancingRequest;
use App\Http\Resources\Events\GameDetailResource;
use App\Models\Event;
use App\Models\Game;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\ResponseField;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class UpdateGameAdvancingController extends Controller
{
    public function __construct(private NameAdvancingAttendee $nameAdvancingAttendee) {}

    #[Endpoint('Name who goes through from a level Knockout Game', 'Any Organiser. Only on a Knockout Game with a Result that is level on every ranked Score Type, until the next Round is Live: changing it while that Round is a Draft pairs it again with the new choice, and once it is Live or has results the change is refused. The Result itself is untouched and still stands as a draw. The next Round cannot be paired until every level Game in the Round has someone named.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[UrlParam('game_id', 'integer', 'The id of the game.', example: 1)]
    #[Response(['data' => [
        'id' => 18,
        'table_number' => 2,
        'is_bye' => false,
        'round' => ['id' => 4, 'number' => 1, 'name' => 'Round 1', 'status' => 'live'],
        'score_types' => [['slug' => 'match-points', 'name' => 'Match Points', 'abbreviation' => 'MP', 'is_primary' => false, 'is_derived' => true], ['slug' => 'victory-points', 'name' => 'Victory Points', 'abbreviation' => 'VP', 'is_primary' => true, 'is_derived' => false]],
        'result' => [
            'submitted_at' => '2026-09-12T14:05:00+00:00',
            'submitted_by' => ['id' => 12, 'name' => 'Ada Lovelace'],
            'edited_at' => null,
            'edited_by' => null,
            'is_flagged' => false,
            'flag' => null,
        ],
        'advancing' => ['attendee_id' => 9, 'needs_choice' => true, 'is_choice_open' => true],
        'attendees' => [[
            'id' => 9,
            'name' => 'Ada and Grace',
            'is_winner' => false,
            'members' => [['id' => 12, 'name' => 'Ada Lovelace', 'faction' => ['id' => 3, 'name' => 'Sons of Horus'], 'army_list' => 'Legion Tactical Squad, 10 models...']],
            'scores' => ['match-points' => 1, 'victory-points' => 70],
        ]],
    ]])]
    #[ResponseField('data.advancing', 'object', 'Who goes through from a Knockout Game. Null in any other format.', nullable: true)]
    #[ResponseField('data.advancing.attendee_id', 'integer', 'The Attendee who goes through: the ranked winner, or the one an Organiser named from a level Game. Null while a level Game awaits that choice.', nullable: true)]
    #[ResponseField('data.advancing.needs_choice', 'boolean', 'Whether the Game is played and level on every ranked Score Type, so an Organiser names who goes through.')]
    #[ResponseField('data.advancing.is_choice_open', 'boolean', 'Whether that choice can still be made or changed: true until the next Round is Live or has results, a Draft one being paired again to follow a change.')]
    #[Response(status: 422, content: ['message' => 'This game is not level, so its result already says who goes through.'], description: 'Not a Knockout Game, not level on every ranked Score Type (or not played yet), or the next Round is Live or has results; or the Attendee is not one of the two in the Game.')]
    public function __invoke(UpdateGameAdvancingRequest $request, Event $event, Game $game): GameDetailResource
    {
        $game = $this->nameAdvancingAttendee->execute($game, $request->integer('attendee_id'));

        return GameDetailResource::make($game->load(GameDetailResource::RELATIONS));
    }
}
