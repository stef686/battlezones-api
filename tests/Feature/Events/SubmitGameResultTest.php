<?php

use App\Enums\EventStatus;
use App\Enums\ResultActivity;
use App\Events\ResultSubmitted;
use App\Models\Event as EventModel;
use App\Models\EventAttendee;
use App\Models\EventScoreType;
use App\Models\Game;
use App\Models\GameScore;
use App\Models\Round;
use App\Models\User;
use App\Notifications\Events\ResultActivityNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

test('a player submits victory points for both attendees in their game', function () {
    $event = EventModel::factory()->active()->create();
    $victoryPoints = EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create(['table_number' => 4]);
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertSuccessful();

    expect(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $mine->id)->value('value'))->toBe('85.00')
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $theirs->id)->value('value'))->toBe('70.00');
});

test('it records who submitted the result and when', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertSuccessful();

    $game->refresh();

    expect($game->submitted_by_user_id)->toBe($player->id)
        ->and($game->submitted_at)->not->toBeNull();
});

test('a contradicting second submission is rejected and the first result stands', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $opponent = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember($opponent)->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $url = route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]);

    $this->actingAs($player)
        ->postJson($url, [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertSuccessful();

    $this->actingAs($opponent)
        ->postJson($url, [
            'scores' => [
                $mine->id => ['victory-points' => 10],
                $theirs->id => ['victory-points' => 99],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('message', 'A result has already been submitted for this game. Flag it if it needs correcting.');

    $game->refresh();

    expect($game->submitted_by_user_id)->toBe($player->id)
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $mine->id)->value('value'))->toBe('85.00')
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $theirs->id)->value('value'))->toBe('70.00');
});

test('it rejects client-supplied match points', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();
    EventScoreType::factory()->matchPoints()->rankedAt(1)->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85, 'match-points' => 3],
                $theirs->id => ['victory-points' => 70, 'match-points' => 0],
            ],
        ])
        ->assertStatus(422);

    $game->refresh();

    expect($game->hasResult())->toBeFalse()
        ->and(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
});

test('it derives match points from the submitted victory points', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();
    $matchPoints = EventScoreType::factory()->matchPoints(win: 3, draw: 1, loss: 0)->rankedAt(1)->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.attendees.0.scores.match-points', '3.00');

    expect(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $theirs->id)->where('event_score_type_id', $matchPoints->id)->value('value'))->toBe('0.00');
});

test('submission is rejected while the round is still a draft', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertNotFound();

    expect(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
});

test('a player who is not in the game cannot submit its result', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $outsider = User::factory()->create();
    EventAttendee::factory()->for($event)->withMember($outsider)->create();

    $one = EventAttendee::factory()->for($event)->withMember()->create();
    $two = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$one->id, $two->id]);

    $this->actingAs($outsider)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $one->id => ['victory-points' => 85],
                $two->id => ['victory-points' => 70],
            ],
        ])
        ->assertForbidden();

    expect(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
});

test('it requires authentication', function () {
    $event = EventModel::factory()->active()->create();
    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();

    $this->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [])
        ->assertUnauthorized();
});

test('a game belonging to another event is not found', function () {
    $event = EventModel::factory()->active()->create();
    $otherEvent = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($otherEvent)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($otherEvent)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($otherEvent)->withMember()->create();

    $round = Round::factory()->for($otherEvent)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertNotFound();
});

test('it fires a result submitted event', function () {
    Event::fake([ResultSubmitted::class]);

    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertSuccessful();

    Event::assertDispatched(ResultSubmitted::class, fn (ResultSubmitted $dispatched): bool => $dispatched->game->is($game)
        && $dispatched->submittedBy->is($player));
});

test('a player in a bye cannot submit its result', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->bye()->create();
    $game->attendees()->attach([$mine->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [$mine->id => ['victory-points' => 85]],
        ])
        ->assertForbidden();
});

test('it rejects a submission that misses an attendee', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [$mine->id => ['victory-points' => 85]],
        ])
        ->assertJsonValidationErrors('scores');
});

test('the conflict response carries the stored result, so a lost response is not mistaken for a dispute', function () {
    [$event, $game, $mine, $theirs, $player] = submittedGame();

    $url = route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]);

    // The Player's first submission landed; only its response was lost, so the
    // retry looks exactly like the request that succeeded.
    $response = $this->actingAs($player)
        ->postJson($url, [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertStatus(409);

    $response
        ->assertJsonPath('message', 'A result has already been submitted for this game. Flag it if it needs correcting.')
        ->assertJsonPath('data.id', $game->id)
        ->assertJsonPath('data.result.submitted_by.id', $player->id)
        ->assertJsonPath('data.result.submitted_at', $game->fresh()->submitted_at->toIso8601String());

    $scores = collect($response->json('data.attendees'))->keyBy('id');

    expect($scores[$mine->id]['scores']['victory-points'])->toEqual(85)
        ->and($scores[$theirs->id]['scores']['victory-points'])->toEqual(70);
});

test('the conflict body is shaped like the successful submission, so one reader handles both', function () {
    [$event, $game, $mine, $theirs] = submittedGame();

    $opponent = $theirs->memberships()->firstOrFail()->user;

    $conflict = $this->actingAs($opponent)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 10],
                $theirs->id => ['victory-points' => 99],
            ],
        ])
        ->assertStatus(409)
        ->json('data');

    $success = $this->getJson(route('events.games.show', ['event' => $event->slug, 'game' => $game->id]))
        ->assertSuccessful()
        ->json('data');

    expect(array_keys($conflict))->toBe(array_keys($success))
        ->and(array_keys($conflict['result']))->toBe(array_keys($success['result']));
});

test('a rejected submission still writes nothing', function () {
    [$event, $game, $mine, $theirs, $player] = submittedGame();

    $opponent = $theirs->memberships()->firstOrFail()->user;

    $this->actingAs($opponent)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 10],
                $theirs->id => ['victory-points' => 99],
            ],
        ])
        ->assertStatus(409);

    $game->refresh();

    expect($game->submitted_by_user_id)->toBe($player->id)
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $mine->id)->value('value'))->toBe('85.00')
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $theirs->id)->value('value'))->toBe('70.00');
});

test('nobody submits a result before the event is under way, not even an organiser playing in it', function (EventStatus $status) {
    $event = EventModel::factory()->create(['status' => $status]);
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    // Seeing the Round is not playing it: an Organiser reads pairings early,
    // but results wait for the Event to be under way like everyone else's.
    $organiser = coOrganiserOf($event);
    $mine = EventAttendee::factory()->for($event)->withMember($organiser)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $game = Game::factory()->for(Round::factory()->for($event)->live())->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    $this->actingAs($organiser)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85],
                $theirs->id => ['victory-points' => 70],
            ],
        ])
        ->assertNotFound();

    expect(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
})->with('statuses before rounds are public');

test('a result missing a submitted score type for any attendee is refused', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->for($event)->create(['name' => 'Kill Points', 'abbreviation' => 'KP', 'slug' => 'kill-points', 'display_order' => 0]);
    EventScoreType::factory()->for($event)->create(['name' => 'Secondary Objectives', 'abbreviation' => 'SO', 'slug' => 'secondary-objectives', 'display_order' => 1]);
    EventScoreType::factory()->matchPoints()->rankedAt(1)->for($event)->create(['display_order' => 2]);

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $game = Game::factory()->for(Round::factory()->for($event)->live())->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    // Kill Points is the column Match Points are worked out from, so leaving
    // it out is the case that would reach the derivation with nothing to read.
    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['kill-points' => 12, 'secondary-objectives' => 3],
                $theirs->id => ['secondary-objectives' => 2],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["scores.{$theirs->id}.kill-points" => 'Enter Kill Points for every team.'])
        ->assertJsonMissingValidationErrors(["scores.{$mine->id}.kill-points", "scores.{$mine->id}.secondary-objectives"]);

    expect($game->refresh()->hasResult())->toBeFalse()
        ->and(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
});

test('a complete result in an event without victory points is stored and match points are worked out from its first submitted score type', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->for($event)->create(['name' => 'Kill Points', 'slug' => 'kill-points', 'display_order' => 0]);
    EventScoreType::factory()->for($event)->create(['name' => 'Secondary Objectives', 'slug' => 'secondary-objectives', 'display_order' => 1]);
    $matchPoints = EventScoreType::factory()->matchPoints(win: 3, draw: 1, loss: 0)->rankedAt(1)->for($event)->create(['display_order' => 2]);

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $game = Game::factory()->for(Round::factory()->for($event)->live())->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    // Theirs wins on Secondary Objectives, so Match Points following Kill
    // Points proves which column they are worked out from.
    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['kill-points' => 12, 'secondary-objectives' => 1],
                $theirs->id => ['kill-points' => 8, 'secondary-objectives' => 5],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.result.submitted_by.id', $player->id);

    $matchPointsOf = fn (EventAttendee $attendee): ?string => GameScore::query()
        ->where('game_id', $game->id)
        ->where('event_attendee_id', $attendee->id)
        ->where('event_score_type_id', $matchPoints->id)
        ->value('value');

    expect(GameScore::query()->where('game_id', $game->id)->count())->toBe(6)
        ->and($matchPointsOf($mine))->toBe('3.00')
        ->and($matchPointsOf($theirs))->toBe('0.00');
});

test('a score with more decimal places than are stored is refused rather than rounded', function () {
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $player = User::factory()->create();
    $mine = EventAttendee::factory()->for($event)->withMember($player)->create();
    $theirs = EventAttendee::factory()->for($event)->withMember()->create();

    $game = Game::factory()->for(Round::factory()->for($event)->live())->create();
    $game->attendees()->attach([$mine->id, $theirs->id]);

    // Stored to two places, 85.555 would land as 85.56: a different number
    // from the one sent, which a retried submission then reads as somebody
    // else's result.
    $this->actingAs($player)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $mine->id => ['victory-points' => 85.555],
                $theirs->id => ['victory-points' => 70.5],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["scores.{$mine->id}.victory-points" => 'Scores can have at most two decimal places.'])
        ->assertJsonMissingValidationErrors(["scores.{$theirs->id}.victory-points"]);

    expect(GameScore::query()->where('game_id', $game->id)->exists())->toBeFalse();
});

/**
 * A live Game between two Attendees, neither of them the Organiser.
 *
 * @return array{0: EventModel, 1: Game, 2: EventAttendee, 3: EventAttendee}
 */
function unscoredGame(): array
{
    $event = EventModel::factory()->active()->create();
    EventScoreType::factory()->victoryPoints()->for($event)->create();

    $home = EventAttendee::factory()->for($event)->withMember()->create();
    $away = EventAttendee::factory()->for($event)->withMember()->create();

    $round = Round::factory()->for($event)->live()->create();
    $game = Game::factory()->for($round)->create();
    $game->attendees()->attach([$home->id, $away->id]);

    return [$event, $game, $home, $away];
}

test('an organiser not in the game submits its result, and is recorded as the submitter', function () {
    [$event, $game, $home, $away] = unscoredGame();
    $organiser = coOrganiserOf($event);

    $this->actingAs($organiser)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $home->id => ['victory-points' => 60],
                $away->id => ['victory-points' => 40],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.result.submitted_by.id', $organiser->id);

    expect($game->refresh()->hasResult())->toBeTrue()
        ->and(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $home->id)->value('value'))->toBe('60.00');
});

test('a player submitting after an organiser is refused, and the organiser\'s scores stand', function () {
    [$event, $game, $home, $away] = unscoredGame();
    $url = route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]);

    $this->actingAs(coOrganiserOf($event))
        ->postJson($url, [
            'scores' => [
                $home->id => ['victory-points' => 60],
                $away->id => ['victory-points' => 40],
            ],
        ])
        ->assertSuccessful();

    $this->actingAs($home->memberships()->first()->user)
        ->postJson($url, [
            'scores' => [
                $home->id => ['victory-points' => 99],
                $away->id => ['victory-points' => 0],
            ],
        ])
        ->assertStatus(409);

    expect(GameScore::query()->where('game_id', $game->id)->where('event_attendee_id', $home->id)->value('value'))->toBe('60.00');
});

test('every player in the game is told when an organiser submits its result', function () {
    Notification::fake();

    [$event, $game, $home, $away] = unscoredGame();
    $organiser = coOrganiserOf($event);

    $this->actingAs($organiser)
        ->postJson(route('events.games.result.store', ['event' => $event->slug, 'game' => $game->id]), [
            'scores' => [
                $home->id => ['victory-points' => 60],
                $away->id => ['victory-points' => 40],
            ],
        ])
        ->assertSuccessful();

    foreach ([$home, $away] as $attendee) {
        Notification::assertSentTo($attendee->memberships()->first()->user, ResultActivityNotification::class, fn (ResultActivityNotification $notification): bool => $notification->activity === ResultActivity::Submitted);
    }
});
