<?php

namespace App\Http\Controllers\Events;

use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotUnpublishRound;
use App\Exceptions\RoundHasResults;
use App\Http\Controllers\Controller;
use App\Http\Resources\Events\RoundDetailResource;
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
class UnpublishRoundController extends Controller
{
    #[Endpoint('Unpublish a Round', 'Organisers only. Returns a Round to Draft so a broken pairing can be fixed out of sight. Rejected once any result exists, and on a Round Robin while a later Round is Live: unpublish the latest first.')]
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

        // The Event's row first, as Publish all takes it, then the Round's:
        // a Publish all under way is waited for, and the Rounds it adds are
        // seen, so no Draft is left between Live Rounds.
        $round = DB::transaction(function () use ($event, $round): Round {
            Event::query()->whereKey($event->getKey())->lockForUpdate()->first();
            $round = Round::query()->whereKey($round->getKey())->lockForUpdate()->firstOrFail();

            if ($event->pairing_format === PairingFormat::RoundRobin) {
                $latestLive = (int) $event->rounds()->live()->max('number');

                if ($latestLive > $round->number) {
                    throw CannotUnpublishRound::laterRoundLive($round->number, $latestLive);
                }
            }

            if ($round->hasResults()) {
                throw RoundHasResults::cannotBeUnpublished($round->number);
            }

            $round->update(['status' => RoundStatus::Draft]);

            return $round;
        });

        $round->loadDetail();

        return RoundDetailResource::make($round);
    }
}
