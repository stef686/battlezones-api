<?php

namespace App\Http\Controllers\Events;

use App\Enums\RoundStatus;
use App\Exceptions\CannotPublishRound;
use App\Http\Controllers\Controller;
use App\Http\Resources\Events\RoundDetailResource;
use App\Jobs\NotifyRoundIsLive;
use App\Models\Event;
use App\Models\Round;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class PublishRoundController extends Controller
{
    #[Endpoint('Publish a Round', 'Organisers only. Makes the Round\'s pairings and table numbers visible to Players. Earlier Rounds stay Live. A Round Robin\'s Round 1 is refused (422) once the field has changed since it was paired; pair it again first.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[UrlParam('round_id', 'integer', 'The id of the round.', example: 1)]
    #[Response(['data' => [
        'id' => 4,
        'number' => 2,
        'name' => 'Round 2',
        'status' => 'live',
        'games' => [[
            'id' => 18,
            'table_number' => 5,
            'is_bye' => false,
            'is_rematch' => false,
            'result' => ['submitted_at' => null, 'is_flagged' => false],
            'attendees' => [[
                'id' => 9,
                'name' => 'Ada and Grace',
                'allegiance' => 'loyalist',
                'members' => [['id' => 12, 'name' => 'Ada Lovelace', 'faction' => ['id' => 3, 'name' => 'Sons of Horus'], 'army_list_locked' => true]],
                'scores' => ['match-points' => 3, 'victory-points' => 85],
            ]],
        ]],
    ]])]
    public function __invoke(Event $event, Round $round): RoundDetailResource
    {
        Gate::authorize('organise', $event);

        // Under Round 1's row lock, which registration takes too: an entry
        // either lands before this reads the field, and is refused below, or
        // waits and finds Round 1 Live.
        $round = DB::transaction(function () use ($event, $round): Round {
            $round = Round::query()->whereKey($round->getKey())->lockForUpdate()->firstOrFail();

            if ($round->number === 1
                && $event->pairing_format->fixesFieldAtRoundOne()
                && ! $event->roundOnePlacesTheField()) {
                throw CannotPublishRound::fieldChanged();
            }

            if (! $event->roundKeepsTheSides($round)) {
                throw CannotPublishRound::sidesChanged();
            }

            $round->update(['status' => RoundStatus::Live]);

            return $round;
        });

        NotifyRoundIsLive::dispatch($round);

        $round->loadDetail();

        return RoundDetailResource::make($round);
    }
}
