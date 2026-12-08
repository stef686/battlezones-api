<?php

namespace App\Http\Controllers\Events;

use App\Actions\Events\CorrectGameResult;
use App\Events\ResultEdited;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\UpdateGameResultRequest;
use App\Http\Resources\Events\GameDetailResource;
use App\Models\Event;
use App\Models\Game;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class UpdateGameResultController extends Controller
{
    public function __construct(private CorrectGameResult $correctGameResult) {}

    #[Endpoint('Correct a Game Result', 'Organisers only, at any point and in any Round, once the Game has a Result: a first entry is a submission. In a Knockout, once the next Round is paired, a correction that changes who went through or leaves the Game level is refused. Correcting is separate from resolving a flag: an Organiser who corrects a result still has to close the flag, and one who finds the result was right can close it without touching the scores.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[UrlParam('game_id', 'integer', 'The id of the game.', example: 1)]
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
        'attendees' => [[
            'id' => 9,
            'name' => 'Ada and Grace',
            'is_winner' => true,
            'members' => [['id' => 12, 'name' => 'Ada Lovelace', 'faction' => ['id' => 3, 'name' => 'Sons of Horus'], 'army_list' => 'Legion Tactical Squad, 10 models...']],
            'scores' => ['match-points' => 3, 'victory-points' => 85],
        ]],
    ]])]
    #[Response(status: 422, content: ['message' => 'There is no result on this game to correct.', 'errors' => ['game' => ['There is no result on this game to correct.']]], description: 'The scores failed validation, or the Game has no Result yet to correct: a first entry is submitted instead.')]
    #[Response(status: 422, content: ['message' => 'Round 2 has been paired with the original winner, so this result can no longer change who went through.'], description: 'A Knockout Game whose next Round is paired, corrected so that someone else, or nobody, goes through.')]
    public function __invoke(UpdateGameResultRequest $request, Event $event, Game $game): GameDetailResource
    {
        $this->correctGameResult->execute($game, $request->scoresByAttendeeId(), $request->user());

        ResultEdited::dispatch($game->refresh(), $request->user());

        $game->load(GameDetailResource::RELATIONS);

        return GameDetailResource::make($game);
    }
}
