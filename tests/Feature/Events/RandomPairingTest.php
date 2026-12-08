<?php

use App\Actions\Events\StoreGameScores;
use App\Enums\Allegiance;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotGeneratePairings;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\Round;
use App\Services\RoundRobinSchedule;
use Illuminate\Database\Eloquent\Collection;

/**
 * A Random Event ranked on Match Points, then Victory Points.
 *
 * @param  array<string, mixed>  $settings
 */
function randomEvent(array $settings = []): Event
{
    $event = pairableEvent($settings);
    $event->update(['pairing_format' => PairingFormat::Random]);

    return $event;
}

/**
 * @return Collection<int, EventAttendee>
 */
function randomField(Event $event, int $count, array $attributes = []): Collection
{
    return EventAttendee::factory()->count($count)->for($event)->withMember()->create($attributes);
}

/**
 * Play a Live Round to fixed results: in each pair the first Attendee scores
 * the first number of Victory Points and the second the second.
 *
 * @param  list<array{EventAttendee, int, EventAttendee, int}>  $results
 * @param  list<EventAttendee>  $byes
 */
function playRandomRound(Event $event, int $number, array $results, array $byes = []): Round
{
    $round = Round::factory()->for($event)->live()->create(['number' => $number]);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    foreach ($results as $index => [$home, $homeScore, $away, $awayScore]) {
        $game = $round->games()->create(['table_number' => $index + 1, 'is_bye' => false]);
        $game->attendees()->attach([$home->id, $away->id]);

        app(StoreGameScores::class)->execute($game, [
            $home->id => [$victoryPoints->id => $homeScore],
            $away->id => [$victoryPoints->id => $awayScore],
        ]);
    }

    foreach ($byes as $attendee) {
        $game = $round->games()->create(['table_number' => null, 'is_bye' => true]);
        $game->attendees()->attach($attendee->id);
        app(StoreGameScores::class)->awardByeWin($game);
    }

    return $round;
}

test('a random event pairs without regard to standings', function () {
    $event = randomEvent();
    [$a, $b, $c, $d, $e, $f, $g, $h] = randomField($event, 8)->all();

    playRandomRound($event, 1, [[$a, 20, $b, 10], [$c, 20, $d, 10], [$e, 20, $f, 10], [$g, 20, $h, 10]]);

    $winners = [$a->id, $c->id, $e->id, $g->id];

    // Swiss folds this field winners against losers, every time. By chance,
    // some draw sits two winners across from each other.
    $winnersMeet = drawRepeatedly($event, fn (Round $round): bool => collect(pairingsOf($round))
        ->contains(fn (array $pair): bool => count(array_intersect($pair, $winners)) === 2));

    expect($winnersMeet)->toContain(true);
});

/**
 * Play every Round but the last of a Round Robin over the field, all drawn,
 * so that exactly one rematch-free pairing is left: the last Round's. The
 * field stays one score group throughout.
 *
 * @param  list<EventAttendee>  $field
 * @return list<list<int>> the only rematch-free pairing left, as pairingsOf() gives it
 */
function leaveOneRematchFreePairing(Event $event, array $field): array
{
    $schedule = new RoundRobinSchedule($field);

    for ($number = 1; $number < $schedule->length(); $number++) {
        playRandomRound($event, $number, array_map(
            fn (array $pair): array => [$pair[0], 15, $pair[1], 15],
            $schedule->round($number)['pairs'],
        ));
    }

    return collect($schedule->round($schedule->length())['pairs'])
        ->map(fn (array $pair): array => collect($pair)->pluck('id')->sort()->values()->all())
        ->sortBy(fn (array $pair): int => $pair[0])
        ->values()
        ->all();
}

test('no rematch is given while any pairing avoids one, even where no split of the field into halves would', function () {
    $event = randomEvent();
    $lastPairingLeft = leaveOneRematchFreePairing($event, randomField($event, 8)->all());

    // Most ways of halving this field put two of the last Round's pairs on
    // the same side, so pairing across one split would force a rematch.
    $draws = drawRepeatedly($event, fn (Round $round): array => pairingsOf($round));

    expect(array_unique($draws, SORT_REGULAR))->toBe([$lastPairingLeft]);
});

test('a field that cannot avoid a rematch is still paired, with as few rematches as it allows', function () {
    $event = randomEvent();
    $field = randomField($event, 6)->all();
    [$a, $b, $c, $d, $e, $f] = $field;

    // a, b, c and d have all met each other; e and f have met nobody. Only
    // one pairing has a single rematch: e and f each take one of the four.
    playRandomRound($event, 1, [[$a, 15, $b, 15], [$c, 15, $d, 15]], [$e, $f]);
    playRandomRound($event, 2, [[$a, 15, $c, 15], [$b, 15, $d, 15]]);
    playRandomRound($event, 3, [[$a, 15, $d, 15], [$b, 15, $c, 15]]);

    $rematchCounts = drawRepeatedly($event, fn (Round $round): int => collect(pairingsOf($round))
        ->filter(fn (array $pair): bool => count(array_intersect($pair, [$e->id, $f->id])) === 0)
        ->count());

    expect(array_unique($rematchCounts))->toBe([1]);
});

test('every game opposes allegiances where the event requires it, with no rematch while one can be avoided', function () {
    $event = randomEvent(['requires_opposed_allegiance' => true]);
    [$l1, $l2, $l3, $l4] = randomField($event, 4, ['allegiance' => Allegiance::Loyalist])->all();
    [$t1, $t2, $t3, $t4] = randomField($event, 4, ['allegiance' => Allegiance::Traitor])->all();

    // Each Loyalist has one Traitor left to meet.
    playRandomRound($event, 1, [[$l1, 15, $t1, 15], [$l2, 15, $t2, 15], [$l3, 15, $t3, 15], [$l4, 15, $t4, 15]]);
    playRandomRound($event, 2, [[$l1, 15, $t4, 15], [$l2, 15, $t1, 15], [$l3, 15, $t2, 15], [$l4, 15, $t3, 15]]);
    playRandomRound($event, 3, [[$l1, 15, $t3, 15], [$l2, 15, $t4, 15], [$l3, 15, $t1, 15], [$l4, 15, $t2, 15]]);

    $draws = drawRepeatedly($event, fn (Round $round): array => pairingsOf($round));

    expect(array_unique($draws, SORT_REGULAR))->toBe([[
        [$l1->id, $t2->id],
        [$l2->id, $t3->id],
        [$l3->id, $t4->id],
        [$l4->id, $t1->id],
    ]]);
});

test('an opposed field is paired loyalist against traitor by chance, the majority side taking the byes', function () {
    $event = randomEvent(['requires_opposed_allegiance' => true]);
    $loyalists = randomField($event, 4, ['allegiance' => Allegiance::Loyalist]);
    randomField($event, 2, ['allegiance' => Allegiance::Traitor]);

    $draws = drawRepeatedly($event, function (Round $round): array {
        $games = $round->games()->with('attendees')->get();

        foreach ($games->where('is_bye', false) as $game) {
            expect($game->attendees->pluck('allegiance')->unique())->toHaveCount(2);
        }

        return $games->where('is_bye', true)->flatMap->attendees->pluck('id')->sort()->values()->all();
    });

    expect(collect($draws)->flatten()->unique()->diff($loyalists->pluck('id')))->toBeEmpty()
        ->and(collect($draws)->every(fn (array $byes): bool => count($byes) === 2))->toBeTrue();
});

test('pairing a draft round again draws afresh', function () {
    $event = randomEvent();
    randomField($event, 8);

    $draws = drawRepeatedly($event, fn (Round $round): array => pairingsOf($round));

    expect(count(array_unique($draws, SORT_REGULAR)))->toBeGreaterThan(1);
});

test('in round 1 the bye goes to anyone in the field, by chance', function () {
    $event = randomEvent();
    randomField($event, 5);

    $byeHolders = drawRepeatedly($event, fn (Round $round): int => byeHoldersIn($round)[0]);

    expect(count(array_unique($byeHolders)))->toBeGreaterThan(1);
});

test('the bye goes by chance to one of those tied for lowest placed who have not had one', function () {
    $event = randomEvent();
    [$a, $b, $c, $d, $e] = randomField($event, 5)->all();

    // a and c win; b and d lose on the same score; e has had the Bye.
    playRandomRound($event, 1, [[$a, 20, $b, 10], [$c, 20, $d, 10]], [$e]);

    $byeHolders = drawRepeatedly($event, fn (Round $round): int => byeHoldersIn($round)[0]);

    expect(collect($byeHolders)->unique()->sort()->values()->all())->toBe([$b->id, $d->id]);
});

test('nobody has a second bye until everyone has had one', function () {
    $event = randomEvent();
    [$a, $b, $c] = randomField($event, 3)->all();

    // c is the only one not to have had a Bye, though it leads the field.
    playRandomRound($event, 1, [[$c, 20, $b, 10]], [$a]);
    playRandomRound($event, 2, [[$c, 20, $a, 10]], [$b]);

    $byeHolders = drawRepeatedly($event, fn (Round $round): int => byeHoldersIn($round)[0]);

    expect(array_unique($byeHolders))->toBe([$c->id]);
});

test('a random event refuses a field it cannot pair, as swiss does', function (array $settings, Closure $field, string $reason) {
    $event = randomEvent($settings);
    $field($event);

    expect(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, $reason);
})->with([
    'a field of one' => [[], fn (Event $event) => randomField($event, 1), 'too few Attendees'],
    'one allegiance only' => [
        ['requires_opposed_allegiance' => true],
        fn (Event $event) => randomField($event, 4, ['allegiance' => Allegiance::Loyalist]),
        'shares one Allegiance',
    ],
]);

test('a random event pairs only on finished results, and no further than its round count', function () {
    $event = randomEvent(['round_count' => 2]);
    randomField($event, 2);
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();

    $publishAndPlay = function (Round $round) use ($victoryPoints): void {
        $round->update(['status' => RoundStatus::Live]);
        $game = $round->games()->with('attendees')->sole();

        app(StoreGameScores::class)->execute($game, $game->attendees
            ->mapWithKeys(fn (EventAttendee $attendee): array => [$attendee->id => [$victoryPoints->id => 15]])
            ->all());
    };

    $roundOne = generatePairings($event);
    $roundOne->update(['status' => RoundStatus::Live]);

    expect(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, 'results outstanding');

    $publishAndPlay($roundOne);
    $publishAndPlay(generatePairings($event));

    expect(fn () => generatePairings($event))->toThrow(CannotGeneratePairings::class, 'scheduled for 2 rounds');
});

test('a random event avoids rematches unless told not to', function () {
    expect(randomEvent()->settings->avoidsRematches)->toBeTrue();
});

test('with rematches allowed, attendees may meet again though a pairing would avoid it', function () {
    $event = randomEvent(['avoids_rematches' => false]);
    [$a, $b, $c, $d] = randomField($event, 4)->all();

    playRandomRound($event, 1, [[$a, 15, $b, 15], [$c, 15, $d, 15]]);

    // Two of the three ways to pair this field avoid a rematch. Paired purely
    // by chance, the third turns up within 60 draws all but certainly: the
    // odds against are about three in a hundred billion.
    $rematched = drawRepeatedly($event, fn (Round $round): bool => in_array([$a->id, $b->id], pairingsOf($round), true), 60);

    expect($rematched)->toContain(true);
});

test('with rematches allowed, byes still go to the lowest placed without one', function () {
    $event = randomEvent(['avoids_rematches' => false]);
    [$a, $b, $c, $d, $e] = randomField($event, 5)->all();

    playRandomRound($event, 1, [[$a, 20, $b, 10], [$c, 20, $d, 10]], [$e]);

    $byeHolders = drawRepeatedly($event, fn (Round $round): int => byeHoldersIn($round)[0]);

    expect(collect($byeHolders)->unique()->sort()->values()->all())->toBe([$b->id, $d->id]);
});
