<?php

namespace App\Http\Controllers\Events;

use App\Actions\Events\RegisterAttendee;
use App\Enums\Allegiance;
use App\Exceptions\EventIsFull;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\StoreEventAttendeeRequest;
use App\Http\Resources\Events\EventAttendeeDetailResource;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class StoreEventAttendeeController extends Controller
{
    #[Endpoint('Register a Team', 'Enters a party for the Event, inviting any Player who has no account yet. A Draft is 404 to anyone but its Organisers, and 422 "Publish the event first." to them.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[Response(status: 201, content: ['data' => [
        'id' => 9,
        'name' => 'Ada and Grace',
        'allegiance' => 'loyalist',
        'members' => [[
            'id' => 12,
            'name' => 'Ada Lovelace',
            'faction' => ['id' => 3, 'name' => 'Sons of Horus'],
            'army_list_locked' => true,
            'army_list' => 'Legion Tactical Squad, 10 models...',
            'clubs' => [['id' => 2, 'name' => 'The Ordo Ludi']],
        ]],
        'checked_in_at' => null,
        'custom_field_responses' => [['id' => 1, 'name' => 'Dietary requirements', 'type' => 'text', 'value' => 'None']],
        'games' => [[
            'id' => 18,
            'round_number' => 2,
            'table_number' => 5,
            'is_bye' => false,
            'scores' => ['match-points' => 3, 'victory-points' => 85],
            'opponents' => [['id' => 11, 'name' => 'Grace and Alan']],
        ]],
    ]])]
    #[Response(['message' => "Round 1 is under way — a round robin can't take new entries."], 403, 'A Round Robin whose Round 1 is Live: its field is fixed, for Organisers too.')]
    #[Response(['message' => 'London Grand Tournament is full. Ask an organiser whether there is a waiting list.'], 409, 'The last place went while this registration was in flight.')]
    public function __invoke(
        StoreEventAttendeeRequest $request,
        Event $event,
        RegisterAttendee $registerAttendee,
    ): JsonResponse {
        abort_unless($event->isVisibleTo($request->user()), 404);

        Gate::authorize('register', $event);

        /** @var list<array{name?: string|null, email: string, faction_id?: int|null, army_list?: string|null}> $players */
        $players = $request->validated('players');

        try {
            $attendee = $registerAttendee->handle(
                event: $event,
                players: $players,
                registeredBy: $request->user(),
                name: $request->validated('name'),
                allegiance: Allegiance::tryFrom((string) $request->validated('allegiance')),
            );
        } catch (EventIsFull $full) {
            return response()->json(['message' => $full->getMessage()], 409);
        }

        $attendee->loadForDetail();

        return EventAttendeeDetailResource::make($attendee)
            ->response()
            ->setStatusCode(201);
    }
}
