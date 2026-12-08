<?php

use App\Actions\Events\CorrectGameResult;
use App\Actions\Events\StoreGameScores;
use App\Enums\EventStatus;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotGeneratePairings;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * A four-entrant Knockout with Round 1 Live and scored: the first Game by
 * table decided, the second level on every ranked Score Type.
 *
 * @return array{0: Event, 1: Round, 2: Game, 3: Game}
 */
function knockoutWithALevelGame(): array
{
    $event = pairableEvent();
    $event->update(['pairing_format' => PairingFormat::Knockout]);
    EventAttendee::factory()->count(4)->for($event)->withMember()->create();

    $round = generatePairings($event);
    $round->update(['status' => RoundStatus::Live]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    [$decided, $level] = $round->games()->with('attendees')->orderBy('table_number')->get()->all();

    app(StoreGameScores::class)->execute($decided, [
        $decided->attendees[0]->id => [$victoryPoints->id => 20],
        $decided->attendees[1]->id => [$victoryPoints->id => 10],
    ]);
    app(StoreGameScores::class)->execute($level, $level->attendees->mapWithKeys(
        fn (EventAttendee $attendee): array => [$attendee->id => [$victoryPoints->id => 15]],
    )->all());
    $round->games()->update(['submitted_at' => now()]);

    return [$event, $round, $decided, $level];
}

function nameAdvancing(Event $event, Game $game, int $attendeeId): TestResponse
{
    return test()->putJson(
        route('events.games.advancing.update', ['event' => $event->slug, 'game' => $game->id]),
        ['attendee_id' => $attendeeId],
    );
}

test('an organiser names who goes through from a level game, and the next round pairs them', function () {
    [$event, , $decided, $level] = knockoutWithALevelGame();
    $chosen = $level->attendees[1];

    $this->actingAs(coOrganiserOf($event));
    nameAdvancing($event, $level, $chosen->id)
        ->assertSuccessful()
        ->assertJsonPath('data.advancing.attendee_id', $chosen->id)
        ->assertJsonPath('data.advancing.needs_choice', true);

    $final = generatePairings($event);

    expect(pairingsOf($final))->toBe([collect([$decided->attendees[0]->id, $chosen->id])->sort()->values()->all()]);
});

test('a player cannot name who goes through', function () {
    [$event, , , $level] = knockoutWithALevelGame();

    $this->actingAs($level->attendees[0]->memberships()->sole()->user);
    nameAdvancing($event, $level, $level->attendees[0]->id)->assertForbidden();

    expect($level->fresh()->advancing_attendee_id)->toBeNull();
});

test('naming who goes through is refused where the result already decides it', function () {
    [$event, , $decided] = knockoutWithALevelGame();

    $this->actingAs(organiserOf($event));
    nameAdvancing($event, $decided, $decided->attendees[1]->id)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This game is not level, so its result already says who goes through.');

    expect($decided->fresh()->advancing_attendee_id)->toBeNull();
});

test('naming who goes through is refused outside a knockout', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $event->update(['pairing_format' => PairingFormat::Swiss]);

    $this->actingAs(organiserOf($event));
    nameAdvancing($event, $level, $level->attendees[0]->id)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only a knockout game has someone who goes through.');
});

test('only one of the two who played can be named', function () {
    [$event, , $decided, $level] = knockoutWithALevelGame();

    $this->actingAs(organiserOf($event));
    nameAdvancing($event, $level, $decided->attendees[0]->id)
        ->assertJsonValidationErrors(['attendee_id' => 'Choose one of the two who played this game.']);
});

test('changing the choice while the next round is a draft pairs it again, and is refused once it is live', function () {
    [$event, , $decided, $level] = knockoutWithALevelGame();
    [$first, $second] = [$level->attendees[0], $level->attendees[1]];
    $this->actingAs(organiserOf($event));

    nameAdvancing($event, $level, $first->id)->assertSuccessful();
    $final = generatePairings($event);

    nameAdvancing($event, $level, $second->id)->assertSuccessful();
    expect(pairingsOf($final))->toBe([collect([$decided->attendees[0]->id, $second->id])->sort()->values()->all()]);

    $final->update(['status' => RoundStatus::Live]);

    nameAdvancing($event, $level, $first->id)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The next round is under way with the original winner.');

    expect($level->fresh()->advancing_attendee_id)->toBe($second->id);
});

test('the next round waits until the level game has someone named', function () {
    [$event, , , $level] = knockoutWithALevelGame();

    expect(fn () => generatePairings($event))
        ->toThrow(CannotGeneratePairings::class, "The game on table {$level->table_number} is level");
    expect($event->rounds()->count())->toBe(1);
});

test('naming who goes through leaves the result a draw', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $before = $level->scores()->orderBy('id')->get(['event_attendee_id', 'event_score_type_id', 'value'])->toArray();

    $this->actingAs(organiserOf($event));
    nameAdvancing($event, $level, $level->attendees[0]->id)
        ->assertSuccessful()
        ->assertJsonPath('data.attendees.0.is_winner', false)
        ->assertJsonPath('data.attendees.1.is_winner', false);

    expect($level->scores()->orderBy('id')->get(['event_attendee_id', 'event_score_type_id', 'value'])->toArray())->toBe($before);
});

test('an event ranked on no score type has every winner named, and then goes on', function () {
    [$event, $round] = knockoutWithALevelGame();
    $event->scoreTypes()->update(['ranking_order' => null]);
    $this->actingAs(organiserOf($event));

    $round->games()->with('attendees')->get()
        ->each(fn (Game $game) => nameAdvancing($event, $game, $game->attendees[0]->id)->assertSuccessful());

    expect(gamesIn(generatePairings($event->fresh())))->toBe(1);
});

test('everyone reading the game sees it awaiting the choice, then who went through', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $event->update(['status' => EventStatus::Active]);
    $reader = User::factory()->create();

    $this->actingAs($reader)
        ->getJson(route('events.games.show', ['event' => $event->slug, 'game' => $level->id]))
        ->assertJsonPath('data.advancing', ['attendee_id' => null, 'needs_choice' => true, 'is_choice_open' => true]);

    $level->forceFill(['advancing_attendee_id' => $level->attendees[1]->id])->save();

    $this->actingAs($reader)
        ->getJson(route('events.games.show', ['event' => $event->slug, 'game' => $level->id]))
        ->assertJsonPath('data.advancing.attendee_id', $level->attendees[1]->id);
});

function gamesIn(Round $round): int
{
    return $round->games()->where('is_bye', false)->count();
}

/**
 * Correct a Game's Result as an Organiser, the given Attendee winning 20–10.
 */
function correctSoThatWins(Event $event, Game $game, EventAttendee $winner): TestResponse
{
    $loser = $game->attendees->firstWhere('id', '!=', $winner->id);

    return test()->putJson(route('events.games.result.update', ['event' => $event->slug, 'game' => $game->id]), [
        'scores' => [
            $winner->id => ['victory-points' => 20],
            $loser->id => ['victory-points' => 10],
        ],
    ]);
}

test('a correction that decides a level game takes the place of the choice', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $level->forceFill(['advancing_attendee_id' => $level->attendees[0]->id])->save();

    $this->actingAs(organiserOf($event));
    correctSoThatWins($event, $level, $level->attendees[1])
        ->assertSuccessful()
        ->assertJsonPath('data.advancing', ['attendee_id' => $level->attendees[1]->id, 'needs_choice' => false, 'is_choice_open' => false]);

    expect($level->fresh()->advancing_attendee_id)->toBeNull();
});

test('once the next round is live, a correction is judged on who went through, the choice included', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    [$chosen, $other] = [$level->attendees[0], $level->attendees[1]];
    $level->forceFill(['advancing_attendee_id' => $chosen->id])->save();
    generatePairings($event)->update(['status' => RoundStatus::Live]);

    $this->actingAs(organiserOf($event));

    correctSoThatWins($event, $level, $other)->assertUnprocessable();
    correctSoThatWins($event, $level, $chosen)->assertSuccessful();
});

test('the attendee not named from a level game is knocked out, and may vote', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    [$chosen, $other] = [$level->attendees[0], $level->attendees[1]];

    expect($event->hasCompletedEveryRound($other))->toBeFalse();

    $level->forceFill(['advancing_attendee_id' => $chosen->id])->save();

    expect($event->hasCompletedEveryRound($other))->toBeTrue()
        ->and($event->hasCompletedEveryRound($chosen))->toBeFalse();
});

test('a correction that decides the game clears a choice named since the game was read', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $readBeforeTheChoice = Game::query()->findOrFail($level->id);
    Game::query()->whereKey($level->id)->update(['advancing_attendee_id' => $level->attendees[0]->id]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    app(CorrectGameResult::class)->execute($readBeforeTheChoice, [
        $level->attendees[0]->id => [$victoryPoints->id => 10],
        $level->attendees[1]->id => [$victoryPoints->id => 20],
    ], organiserOf($event));

    expect($level->fresh()->advancing_attendee_id)->toBeNull();
});

test('an attendee who has dropped cannot be named to go through', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $level->attendees[0]->forceFill(['dropped_at' => now()])->save();

    $this->actingAs(organiserOf($event));
    nameAdvancing($event, $level, $level->attendees[0]->id)
        ->assertJsonValidationErrors(['attendee_id' => 'They have dropped, so they cannot go through.']);

    expect($level->fresh()->advancing_attendee_id)->toBeNull();
});

test('the choice stays open while the next round is a draft, and closes once it is live', function () {
    [$event, , , $level] = knockoutWithALevelGame();
    $level->forceFill(['advancing_attendee_id' => $level->attendees[0]->id])->save();
    $final = generatePairings($event);
    $this->actingAs(organiserOf($event));

    $this->getJson(route('events.games.show', ['event' => $event->slug, 'game' => $level->id]))
        ->assertJsonPath('data.advancing.is_choice_open', true);

    $final->update(['status' => RoundStatus::Live]);

    $this->getJson(route('events.games.show', ['event' => $event->slug, 'game' => $level->id]))
        ->assertJsonPath('data.advancing.is_choice_open', false);
});
