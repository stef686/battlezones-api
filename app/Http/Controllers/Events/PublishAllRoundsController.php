<?php

namespace App\Http\Controllers\Events;

use App\Actions\Events\PublishAllRounds;
use App\Http\Controllers\Controller;
use App\Http\Resources\Events\RoundResource;
use App\Models\Event;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class PublishAllRoundsController extends Controller
{
    #[Endpoint('Publish all Rounds', 'Organisers only, and Round Robin only. Publishes the latest Round if it is a Draft, then pairs and publishes every Round left in the schedule, without waiting on results. Round 1 must be paired first. Only the current Round\'s Players are notified now; each later Round\'s Players are notified when it becomes current. Refused (422) for any other format, before Round 1 is paired, once every Round is published, and where publishing the latest Round alone would be.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[Response(['data' => [
        ['id' => 4, 'number' => 1, 'name' => 'Round 1', 'status' => 'live', 'is_current' => true],
        ['id' => 5, 'number' => 2, 'name' => 'Round 2', 'status' => 'live', 'is_current' => false],
    ]])]
    public function __invoke(Event $event, PublishAllRounds $publishAllRounds): AnonymousResourceCollection
    {
        Gate::authorize('organise', $event);

        return RoundResource::collection($publishAllRounds->execute($event));
    }
}
