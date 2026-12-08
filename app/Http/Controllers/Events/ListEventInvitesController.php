<?php

namespace App\Http\Controllers\Events;

use App\Enums\EventInviteRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\Events\EventInviteResource;
use App\Models\Event;
use App\Models\EventAttendeeMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Knuckles\Scribe\Attributes\Authenticated;
use Knuckles\Scribe\Attributes\Endpoint;
use Knuckles\Scribe\Attributes\Group;
use Knuckles\Scribe\Attributes\Response;
use Knuckles\Scribe\Attributes\UrlParam;

#[Group('Events', 'APIs for Events')]
#[Authenticated]
class ListEventInvitesController extends Controller
{
    /**
     * The Captain Invites still waiting on their holder. A Captain who has
     * entered is an Attendee now and is seen there, and a partner's Invite
     * belongs to the Attendee that asked for them, so neither is listed.
     */
    #[Endpoint('List outstanding Captain Invites', 'Organisers only. The Captains invited to this Event who have not entered yet, in the order they were first invited. Send one again through Invite a Captain with the same email.')]
    #[UrlParam('event_slug', 'string', 'The slug of the event.', example: 'london-grand-tournament')]
    #[Response(['data' => [[
        'id' => 7,
        'role' => 'captain',
        'email' => 'captain@example.com',
        'name' => 'Ada Lovelace',
        'is_claimed' => false,
        'attendee_id' => null,
        'sent_at' => '2026-08-01T10:00:00Z',
        'expires_at' => '2026-09-15T18:00:00Z',
        'has_expired' => false,
        'revoked_at' => null,
    ]]])]
    public function __invoke(Request $request, Event $event): AnonymousResourceCollection
    {
        abort_unless($event->isVisibleTo($request->user()), 404);

        Gate::authorize('organise', $event);

        $invites = $event->invites()
            ->where('role', EventInviteRole::Captain)
            ->whereNotIn('user_id', EventAttendeeMembership::query()
                ->where('event_id', $event->getKey())
                ->select('user_id'))
            ->with('user')
            ->orderBy('id')
            ->get();

        return EventInviteResource::collection($invites);
    }
}
