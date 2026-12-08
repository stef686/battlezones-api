<?php

namespace App\Actions\Events;

use App\Enums\Allegiance;
use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Enums\SortDirection;
use App\Exceptions\CannotGeneratePairings;
use App\Exceptions\RoundHasResults;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventScoreType;
use App\Models\Game;
use App\Models\Round;
use App\Services\BlossomMatcher;
use App\Services\HungarianMatcher;
use App\Services\KnockoutBracket;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Pair the next Round of an Event and leave it in Draft for review.
 *
 * A Round Robin follows its schedule, derived afresh from the Round 1 field
 * every time (ADR 0007); a Knockout follows its bracket. A Random Event is
 * matched by chance over every pairing of the field that avoids a Rematch.
 * Swiss is matched: the field is divided into two sides and matched across
 * them, so the problem is bipartite and exactly solvable. Where the Event
 * opposes Allegiances the sides are the Allegiances themselves; otherwise the
 * ranked field is folded in half.
 */
class GenerateRoundPairings
{
    public function __construct(
        private readonly HungarianMatcher $matcher,
        private readonly BlossomMatcher $blossomMatcher,
        private readonly StoreGameScores $storeGameScores,
    ) {}

    /**
     * One transaction from reading the field to writing the Games, with the
     * field read under a shared lock. An Attendee deleted while this runs
     * would otherwise be paired from a stale read and fail its foreign key on
     * insert; locked, the delete waits for this Round to commit and is then
     * refused because the Attendee has been paired, or commits first and is
     * simply not in the field this reads.
     *
     * The Event's row is locked first and the Event read afresh from it, so
     * its pairing format and settings cannot change between being read and
     * the Round committing: changing the format takes the same lock. Entering
     * takes it first too, so the two never lock in opposite orders.
     */
    public function execute(Event $event): Round
    {
        return DB::transaction(function () use ($event): Round {
            $locked = Event::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $event->setRawAttributes($locked->getAttributes(), sync: true);

            $roundNumber = $this->nextRoundNumber($event);

            $this->guardRoundCount($event, $roundNumber);

            return $this->pair($event, $roundNumber);
        });
    }

    /**
     * Pair a Round Robin's next Round without waiting on the Round before's
     * results: its pairings come from the schedule, not the Standings, so
     * there is nothing for them to wait on. Publish all is the only caller,
     * holding the Event's row lock and having published every Round before.
     *
     * @throws CannotGeneratePairings
     */
    public function pairAhead(Event $event): Round
    {
        $roundNumber = $this->nextRoundNumber($event);

        $this->guardRoundCount($event, $roundNumber);

        return $this->pair($event, $roundNumber, awaitResults: false);
    }

    /**
     * Pair the latest Round again in place, while it is still a Draft with no
     * results: the Round keeps its id, number and schedule block, and its
     * Games are replaced with a fresh Pairing of the field as it stands.
     *
     * The old Games are deleted before the field is read. Left in place, the
     * old Bye's Match Points would count towards Standings, the old pairings
     * would read as previous opponents, and the old Bye as already given. Any
     * refusal rolls the whole transaction back, so the old pairing survives.
     *
     * @throws CannotGeneratePairings
     * @throws RoundHasResults
     */
    public function regenerate(Round $round): Round
    {
        return DB::transaction(function () use ($round): Round {
            $round = Round::query()->whereKey($round->getKey())->lockForUpdate()->firstOrFail();
            $event = $round->event;

            $this->guardCanBePairedAgain($event, $round);

            $round->games()->delete();

            // A Round Robin's Round ahead of play, unpublished after Publish
            // all, is paired again from the schedule, which waits on nothing.
            return $this->pair(
                $event,
                $round->number,
                $round,
                awaitResults: $event->pairing_format !== PairingFormat::RoundRobin,
            );
        });
    }

    /**
     * Checked under the Round's lock, so a publish or a first result landing
     * at the same moment is either seen here or waits for this to commit.
     */
    private function guardCanBePairedAgain(Event $event, Round $round): void
    {
        if (! $round->isDraft()) {
            throw CannotGeneratePairings::notADraft($round->number);
        }

        if ($event->rounds()->where('number', '>', $round->number)->exists()) {
            throw CannotGeneratePairings::notTheLatestRound($round->number);
        }

        if ($round->hasResults()) {
            throw RoundHasResults::cannotBePairedAgain($round->number);
        }
    }

    /**
     * Pair the field into Round $roundNumber: into $existing when pairing a
     * Draft again, otherwise into a new Round.
     *
     * Swiss pairs on a rank order that is the same every time, but gives the
     * Bye by chance among those tied for lowest placed, so in Round 1 it is
     * not always the latest entry's.
     */
    private function pair(Event $event, int $roundNumber, ?Round $existing = null, bool $awaitResults = true): Round
    {
        $this->guardTheRoundBefore($event, $roundNumber, $awaitResults);

        if ($event->pairing_format === PairingFormat::RoundRobin) {
            return $this->pairRoundRobin($event, $roundNumber, $existing);
        }

        if ($event->pairing_format === PairingFormat::Knockout) {
            return $this->pairKnockout($event, $roundNumber, $existing);
        }

        if ($event->pairing_format === PairingFormat::Random) {
            return $this->pairRandom($event, $roundNumber, $existing);
        }

        $rankingScoreTypes = $this->rankingScoreTypes($event);
        $totals = $this->scoreTotals($event);

        $ranked = $this->rankAttendees($event, $rankingScoreTypes, $totals);

        $this->guardField($event, $ranked);

        $scoreGroups = $this->scoreGroups($ranked, $rankingScoreTypes->first(), $totals);
        $previousOpponents = $this->previousOpponents($event);

        $byes = $this->byes(
            $event,
            $this->inStandingsOrder($ranked, $rankingScoreTypes, $totals, tiesByChance: true),
            $this->attendeesGivenByes($event),
        );

        [$sideA, $sideB] = $this->divide($event, $ranked, $byes);

        $assignment = $this->matcher->solve(
            $this->costMatrix($sideA, $sideB, $scoreGroups, $previousOpponents, $ranked->count())
        );

        $pairs = [];

        foreach ($sideA as $index => $attendee) {
            $pairs[] = [$attendee, $sideB[$assignment[$index]]];
        }

        return $this->persist($event, $roundNumber, $existing, $this->inTableOrder($ranked, $pairs), $byes);
    }

    /**
     * Pair the field by chance, Standings playing no part in who meets whom.
     * Byes still go by Standings: to the lowest placed without one, with ties
     * broken by chance, so in Round 1 anyone may take it.
     *
     * @throws CannotGeneratePairings
     */
    private function pairRandom(Event $event, int $roundNumber, ?Round $existing): Round
    {
        $ranked = $this->rankAttendees($event, $this->rankingScoreTypes($event), $this->scoreTotals($event), tiesByChance: true);

        $this->guardField($event, $ranked);

        $byes = $this->byes($event, $ranked, $this->attendeesGivenByes($event));
        $playing = $this->withoutByes($ranked, $byes)->shuffle()->values();

        // With Rematches allowed, nobody counts as met: the field is paired
        // purely by chance. Byes are given as above either way.
        $pairs = $this->pairByChance(
            $event,
            $playing,
            $event->settings->avoidsRematches ? $this->previousOpponents($event) : [],
        );

        return $this->persist($event, $roundNumber, $existing, $this->inTableOrder($ranked, $pairs), $byes);
    }

    /**
     * Match as many Attendees as the field allows with someone they may meet
     * and have not met, then pair whoever is left over with each other.
     *
     * The matching is over every pairing of the field, not across two halves
     * of it, so a rematch-free Round is found whenever one exists. It is also
     * maximum: no two Attendees left over could have met afresh, so each pair
     * of them is a rematch and there are as few rematches as the field
     * allows. Chance comes from the order the field is shuffled into.
     *
     * @param  Collection<int, EventAttendee>  $playing  in the order chance put them
     * @param  array<int, array<int, true>>  $previousOpponents
     * @return list<array{EventAttendee, EventAttendee}>
     */
    private function pairByChance(Event $event, Collection $playing, array $previousOpponents): array
    {
        $opposesAllegiances = $event->settings->requiresOpposedAllegiance;
        $neighbours = [];

        foreach ($playing as $index => $attendee) {
            $neighbours[$index] = [];

            foreach ($playing as $otherIndex => $other) {
                $mayMeet = $index !== $otherIndex
                    && ! isset($previousOpponents[$attendee->id][$other->id])
                    && (! $opposesAllegiances || $attendee->allegiance !== $other->allegiance);

                if ($mayMeet) {
                    $neighbours[$index][] = $otherIndex;
                }
            }
        }

        $pairs = [];
        $leftOver = [];

        foreach ($this->blossomMatcher->maximumMatching($neighbours) as $index => $mate) {
            if ($mate === null) {
                $leftOver[] = $playing[$index];
            } elseif ($index < $mate) {
                $pairs[] = [$playing[$index], $playing[$mate]];
            }
        }

        return [...$pairs, ...$this->pairLeftOver($leftOver, $opposesAllegiances)];
    }

    /**
     * Each matched pair takes one Attendee of each Allegiance, and the Byes
     * have evened the two sides out, so as many of each are left over.
     *
     * @param  list<EventAttendee>  $leftOver
     * @return list<array{EventAttendee, EventAttendee}>
     */
    private function pairLeftOver(array $leftOver, bool $opposesAllegiances): array
    {
        if (! $opposesAllegiances) {
            /** @var list<array{EventAttendee, EventAttendee}> */
            return array_chunk($leftOver, 2);
        }

        $loyalists = array_values(array_filter($leftOver, fn (EventAttendee $attendee): bool => $attendee->allegiance === Allegiance::Loyalist));
        $traitors = array_values(array_filter($leftOver, fn (EventAttendee $attendee): bool => $attendee->allegiance === Allegiance::Traitor));

        return array_map(null, $loyalists, $traitors);
    }

    /**
     * Round $roundNumber of the schedule the Round 1 field yields: slot
     * ((k − 1) mod S) + 1 of a schedule S Rounds long, so a Round count past
     * the schedule meets the same pairs again.
     *
     * Standings play no part: who meets whom was settled the moment Round 1
     * fixed the field, so every Round is read off the same schedule, and
     * pairing one again re-derives the same Games.
     *
     * @throws CannotGeneratePairings
     */
    private function pairRoundRobin(Event $event, int $roundNumber, ?Round $existing): Round
    {
        $field = $roundNumber === 1
            ? $event->attendees()->whereNull('dropped_at')->orderBy('id')->sharedLock()->get()
            : $event->roundOneField();

        $this->guardField($event, $field);

        $schedule = $event->roundRobinSchedule($field);

        // Without a round count the Event plays one pass. With one, it plays
        // that many Rounds, starting the schedule again past its end (#274);
        // `guardRoundCount()` has already refused anything beyond it.
        if ($event->settings->roundCount === null && $roundNumber > $schedule->length()) {
            throw $event->settings->requiresOpposedAllegiance
                ? CannotGeneratePairings::opposedScheduleComplete()
                : CannotGeneratePairings::scheduleComplete();
        }

        // The schedule keeps the Dropped, so count who is still standing, as
        // Swiss does: otherwise the last one left would take a Bye a Round,
        // free Match Points, until the schedule ran out.
        $standing = $field->reject(fn (EventAttendee $attendee): bool => $attendee->isDropped());

        if ($standing->count() < 2) {
            throw CannotGeneratePairings::tooFewAttendees();
        }

        // The schedule keeps the Dropped, so `guardField()` above saw both
        // sides; once one side has all dropped, every Game left would be a
        // free Bye, so it is refused as Swiss refuses a one-sided field.
        if ($event->settings->requiresOpposedAllegiance && $standing->pluck('allegiance')->unique()->count() < 2) {
            throw CannotGeneratePairings::allegianceOneSided();
        }

        ['pairs' => $pairs, 'byes' => $byes] = $this->withoutTheDropped($schedule->round($roundNumber));

        return $this->persist($event, $roundNumber, $existing, $pairs, $byes);
    }

    /**
     * Round 1 draws the field at random into a bracket; every later Round
     * pairs the winners of neighbouring slots of the Round before, so pairing
     * one again re-derives the same Games.
     *
     * @throws CannotGeneratePairings
     */
    private function pairKnockout(Event $event, int $roundNumber, ?Round $existing): Round
    {
        if ($roundNumber === 1) {
            $field = $event->attendees()->whereNull('dropped_at')->sharedLock()->get();

            if ($field->count() < 2) {
                throw CannotGeneratePairings::tooFewAttendees();
            }

            return $this->persistBracket($event, $roundNumber, $existing, KnockoutBracket::roundOne($field->shuffle()->values()->all()));
        }

        // Round 1 fills every slot of its bracket; each Round after has half
        // as many, some of them empty where both Attendees due there dropped.
        $roundOneSlots = $event->rounds()->where('number', 1)->sole()->games()->count();
        $previousSlots = $roundOneSlots >> ($roundNumber - 2);

        if ($previousSlots < 2) {
            throw CannotGeneratePairings::knockoutHasAWinner();
        }

        // Under the previous Round's row lock, which naming who goes through
        // and correcting a Result take too, so neither can change who went
        // through between this reading it and the new Round committing.
        $previousRound = Round::lockNumbered($event->getKey(), $roundNumber - 1)
            ?? throw (new ModelNotFoundException())->setModel(Round::class);
        $previous = $previousRound->games()->with(['attendees', 'scores'])->get()->keyBy('bracket_slot');

        $rankingScoreTypes = $this->rankingScoreTypes($event);
        $advancing = [];

        for ($slot = 0; $slot < $previousSlots; $slot++) {
            $game = $previous->get($slot);
            $advancing[$slot] = $game instanceof Game ? $this->advancingFrom($game, $rankingScoreTypes) : null;
        }

        return $this->persistBracket($event, $roundNumber, $existing, array_chunk($advancing, 2));
    }

    /**
     * Who goes through from a Knockout Game, as the Game page reads it
     * (`Game::goesThroughId()`): a Bye's holder, the Attendee ahead on the
     * first ranked Score Type that separates the two, or, where none does,
     * the one an Organiser named. Nobody,
     * where that Attendee has since dropped: the slot then passes a Bye on to
     * whoever was due to meet them, as a Round Robin's schedule does.
     *
     * @param  Collection<int, EventScoreType>  $rankingScoreTypes
     *
     * @throws CannotGeneratePairings where nothing separates the two and nobody is named
     */
    private function advancingFrom(Game $game, Collection $rankingScoreTypes): ?EventAttendee
    {
        $winnerId = $game->goesThroughId($rankingScoreTypes);

        if ($winnerId === null) {
            throw $rankingScoreTypes->isEmpty()
                ? CannotGeneratePairings::nothingRanksAKnockoutGame($game->table_number)
                : CannotGeneratePairings::levelKnockoutGame($game->table_number);
        }

        $winner = $game->attendees->firstWhere('id', $winnerId);

        return $winner?->isDropped() === false ? $winner : null;
    }

    /**
     * A scheduled Round with the Dropped taken out of it: the opponent each
     * one leaves stranded takes a Bye in its place, a win like any other, and
     * a Bye the schedule gave a Dropped Attendee goes to nobody.
     *
     * Read from `dropped_at` as it stands each time a Round is paired, so an
     * un-Drop puts the Attendee back in its slots from the next Round paired,
     * and pairing a Draft again picks up either (#275).
     *
     * @param  array{pairs: list<array{EventAttendee, EventAttendee}>, byes: list<EventAttendee>}  $scheduled
     * @return array{pairs: list<array{EventAttendee, EventAttendee}>, byes: list<EventAttendee>}
     */
    private function withoutTheDropped(array $scheduled): array
    {
        $pairs = [];
        $byes = array_values(array_filter(
            $scheduled['byes'],
            fn (EventAttendee $attendee): bool => ! $attendee->isDropped(),
        ));

        foreach ($scheduled['pairs'] as $pair) {
            $staying = array_values(array_filter($pair, fn (EventAttendee $attendee): bool => ! $attendee->isDropped()));

            match (count($staying)) {
                2 => $pairs[] = $pair,
                1 => $byes[] = $staying[0],
                default => null,
            };
        }

        return ['pairs' => $pairs, 'byes' => $byes];
    }

    /**
     * An Event that has not declared a round count is open-ended, so it is only
     * a ceiling when one is set.
     */
    private function guardRoundCount(Event $event, int $roundNumber): void
    {
        $roundCount = $event->settings->roundCount;

        if ($roundCount !== null && $roundNumber > $roundCount) {
            throw CannotGeneratePairings::roundCountReached($roundCount);
        }
    }

    private function nextRoundNumber(Event $event): int
    {
        return ((int) $event->rounds()->max('number')) + 1;
    }

    /**
     * A Round can only be paired on finished results.
     *
     * A Draft Round trips the same guard: none of its Games have been played,
     * so pairing past it would strand a Round nobody has seen.
     */
    private function guardTheRoundBefore(Event $event, int $roundNumber, bool $awaitResults = true): void
    {
        $latest = $event->rounds()->where('number', '<', $roundNumber)->orderByDesc('number')->first();

        if (! $latest instanceof Round) {
            return;
        }

        if ($latest->isDraft()) {
            throw CannotGeneratePairings::roundNotPublished($latest->number);
        }

        if ($awaitResults && $this->hasOutstandingResults($latest)) {
            throw CannotGeneratePairings::resultsOutstanding($latest->number);
        }
    }

    /**
     * Whether any Attendee is still without a score in this Round.
     *
     * Byes are exempt: nothing was contested, and their Match Points come from
     * the Bye itself rather than from a submission that could be outstanding.
     */
    private function hasOutstandingResults(Round $round): bool
    {
        return DB::table('game_attendee')
            ->join('games', 'games.id', '=', 'game_attendee.game_id')
            ->where('games.round_id', $round->getKey())
            ->where('games.is_bye', false)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('game_scores')
                    ->whereColumn('game_scores.game_id', 'game_attendee.game_id')
                    ->whereColumn('game_scores.event_attendee_id', 'game_attendee.event_attendee_id');
            })
            ->exists();
    }

    /**
     * Reject a field no legal Round can be built from, while it is still an
     * Organiser's data problem rather than a Round full of Byes.
     *
     * @param  Collection<int, EventAttendee>  $ranked
     */
    private function guardField(Event $event, Collection $ranked): void
    {
        if ($ranked->count() < 2) {
            throw CannotGeneratePairings::tooFewAttendees();
        }

        if (! $event->settings->requiresOpposedAllegiance) {
            return;
        }

        $withoutAllegiance = $ranked->whereNull('allegiance')->count();

        if ($withoutAllegiance > 0) {
            throw CannotGeneratePairings::allegianceMissing($withoutAllegiance);
        }

        if ($ranked->pluck('allegiance')->unique()->count() < 2) {
            throw CannotGeneratePairings::allegianceOneSided();
        }
    }

    /**
     * The field in Standings order: each ranking Score Type in precedence,
     * then by id so that a given field always ranks the same way, or, where
     * $tiesByChance, in an order chance decides.
     *
     * @param  Collection<int, EventScoreType>  $rankingScoreTypes
     * @param  array<int, array<int, float>>  $totals
     * @return Collection<int, EventAttendee>
     */
    private function rankAttendees(Event $event, Collection $rankingScoreTypes, array $totals, bool $tiesByChance = false): Collection
    {
        // A Dropped Attendee is not in the field: it left, and pairing it
        // would sit an opponent across from an empty chair. Its results still
        // count for everyone it already played, which the totals carry.
        $attendees = $event->attendees()->whereNull('dropped_at')->orderBy('id')->sharedLock()->get();

        return $this->inStandingsOrder($attendees, $rankingScoreTypes, $totals, $tiesByChance);
    }

    /**
     * $attendees in Standings order, ties broken by id or, where
     * $tiesByChance, by chance.
     *
     * @param  Collection<int, EventAttendee>  $attendees
     * @param  Collection<int, EventScoreType>  $rankingScoreTypes
     * @param  array<int, array<int, float>>  $totals
     * @return Collection<int, EventAttendee>
     */
    private function inStandingsOrder(Collection $attendees, Collection $rankingScoreTypes, array $totals, bool $tiesByChance): Collection
    {
        if ($tiesByChance) {
            $attendees = $attendees->shuffle()->values();
        }

        $keys = [];

        foreach ($attendees as $position => $attendee) {
            $key = [];

            foreach ($rankingScoreTypes as $scoreType) {
                $total = $totals[$attendee->id][$scoreType->id] ?? 0.0;

                $key[] = $scoreType->sort_direction === SortDirection::Desc ? -$total : $total;
            }

            $key[] = (float) ($tiesByChance ? $position : $attendee->id);
            $keys[$attendee->id] = $key;
        }

        return $attendees
            ->sort(fn (EventAttendee $a, EventAttendee $b): int => $keys[$a->id] <=> $keys[$b->id])
            ->values();
    }

    /**
     * @return Collection<int, EventScoreType>
     */
    private function rankingScoreTypes(Event $event): Collection
    {
        if (! $event->relationLoaded('scoreTypes')) {
            $event->load('scoreTypes');
        }

        return $event->scoreTypes
            ->whereNotNull('ranking_order')
            ->sortBy('ranking_order')
            ->values();
    }

    /**
     * Accumulated totals per Attendee per Score Type, in one query.
     *
     * @return array<int, array<int, float>>
     */
    private function scoreTotals(Event $event): array
    {
        return DB::table('game_scores')
            ->join('games', 'games.id', '=', 'game_scores.game_id')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $event->getKey())
            ->groupBy('game_scores.event_attendee_id', 'game_scores.event_score_type_id')
            ->select([
                'game_scores.event_attendee_id',
                'game_scores.event_score_type_id',
                DB::raw('SUM(game_scores.value) as total'),
            ])
            ->get()
            ->groupBy('event_attendee_id')
            ->map(fn ($rows): array => $rows
                ->mapWithKeys(fn ($row): array => [(int) $row->event_score_type_id => (float) $row->total])
                ->all())
            ->all();
    }

    /**
     * The score group each Attendee sits in, zero being the top.
     *
     * Grouping is on the leading ranking Score Type — Match Points, not the
     * tiebreakers — so that a Victory Point margin does not put two Attendees
     * on the same record into different groups.
     *
     * @param  Collection<int, EventAttendee>  $ranked
     * @param  array<int, array<int, float>>  $totals
     * @return array<int, int>
     */
    private function scoreGroups(Collection $ranked, ?EventScoreType $primary, array $totals): array
    {
        if (! $primary instanceof EventScoreType) {
            return $ranked->mapWithKeys(fn (EventAttendee $a): array => [$a->id => 0])->all();
        }

        $groups = [];
        $group = -1;
        $previousTotal = null;

        foreach ($ranked as $attendee) {
            $total = $totals[$attendee->id][$primary->id] ?? 0.0;

            if ($previousTotal === null || $total !== $previousTotal) {
                $group++;
                $previousTotal = $total;
            }

            $groups[$attendee->id] = $group;
        }

        return $groups;
    }

    /**
     * Who each Attendee has already met at this Event.
     *
     * @return array<int, array<int, true>>
     */
    private function previousOpponents(Event $event): array
    {
        $rows = DB::table('game_attendee as side')
            ->join('game_attendee as opponent', function ($join): void {
                $join->on('side.game_id', '=', 'opponent.game_id')
                    ->whereColumn('side.event_attendee_id', '!=', 'opponent.event_attendee_id');
            })
            ->join('games', 'games.id', '=', 'side.game_id')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $event->getKey())
            ->select('side.event_attendee_id as attendee_id', 'opponent.event_attendee_id as opponent_id')
            ->get();

        $met = [];

        foreach ($rows as $row) {
            $met[(int) $row->attendee_id][(int) $row->opponent_id] = true;
        }

        return $met;
    }

    /**
     * @return array<int, true>
     */
    private function attendeesGivenByes(Event $event): array
    {
        $attendeeIds = DB::table('game_attendee')
            ->join('games', 'games.id', '=', 'game_attendee.game_id')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $event->getKey())
            ->where('games.is_bye', true)
            ->pluck('game_attendee.event_attendee_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_fill_keys($attendeeIds, true);
    }

    /**
     * Divide the field, less those sitting out on $byes, into the two sides
     * of the matching, each in rank order.
     *
     * @param  Collection<int, EventAttendee>  $ranked
     * @param  list<EventAttendee>  $byes
     * @return array{Collection<int, EventAttendee>, Collection<int, EventAttendee>}
     */
    private function divide(Event $event, Collection $ranked, array $byes): array
    {
        if ($event->settings->requiresOpposedAllegiance) {
            return [
                $this->withoutByes($ranked->where('allegiance', Allegiance::Loyalist)->values(), $byes),
                $this->withoutByes($ranked->where('allegiance', Allegiance::Traitor)->values(), $byes),
            ];
        }

        $playing = $this->withoutByes($ranked, $byes);
        $half = intdiv($playing->count(), 2);

        return [$playing->take($half)->values(), $playing->skip($half)->values()];
    }

    /**
     * Whoever sits out so the rest can all be paired: the majority
     * Allegiance's surplus where the Event opposes them, otherwise one
     * Attendee from an odd field.
     *
     * @param  Collection<int, EventAttendee>  $ranked
     * @param  array<int, true>  $alreadyGivenByes
     * @return list<EventAttendee>
     */
    private function byes(Event $event, Collection $ranked, array $alreadyGivenByes): array
    {
        if (! $event->settings->requiresOpposedAllegiance) {
            return $this->chooseByes($ranked, $ranked->count() % 2, $alreadyGivenByes);
        }

        $loyalists = $ranked->where('allegiance', Allegiance::Loyalist)->values();
        $traitors = $ranked->where('allegiance', Allegiance::Traitor)->values();
        $majority = $loyalists->count() >= $traitors->count() ? $loyalists : $traitors;

        return $this->chooseByes($majority, abs($loyalists->count() - $traitors->count()), $alreadyGivenByes);
    }

    /**
     * @param  Collection<int, EventAttendee>  $side
     * @param  list<EventAttendee>  $byes
     * @return Collection<int, EventAttendee>
     */
    private function withoutByes(Collection $side, array $byes): Collection
    {
        $sittingOut = array_column($byes, 'id');

        return $side
            ->reject(fn (EventAttendee $attendee): bool => in_array($attendee->id, $sittingOut, true))
            ->values();
    }

    /**
     * The Bye goes to the lowest-ranked eligible Attendee that has not already
     * had one. Once everyone eligible has had one somebody must still sit out,
     * so the rule relaxes to lowest-ranked rather than failing.
     *
     * @param  Collection<int, EventAttendee>  $candidates  in rank order
     * @param  array<int, true>  $alreadyGivenByes
     * @return list<EventAttendee>
     */
    private function chooseByes(Collection $candidates, int $count, array $alreadyGivenByes): array
    {
        if ($count <= 0) {
            return [];
        }

        $lowestRankedFirst = $candidates->reverse()->values();

        $neverHadOne = $lowestRankedFirst
            ->reject(fn (EventAttendee $attendee): bool => isset($alreadyGivenByes[$attendee->id]))
            ->take($count);

        $shortfall = $count - $neverHadOne->count();

        if ($shortfall <= 0) {
            return $neverHadOne->values()->all();
        }

        $repeats = $lowestRankedFirst
            ->reject(fn (EventAttendee $attendee): bool => $neverHadOne->contains('id', $attendee->id))
            ->take($shortfall);

        return $neverHadOne->concat($repeats)->values()->all();
    }

    /**
     * Score-group distance, squared so that the matcher spreads pair-downs
     * evenly rather than treating one four-group drop as two two-group drops,
     * plus a rematch penalty large enough to outweigh every possible
     * arrangement of the rest of the matrix.
     *
     * The penalty stays finite on purpose: rematches are then avoided whenever
     * any alternative exists, but a pairing still comes back when the field is
     * genuinely stuck, which is what the flagging story assumes.
     *
     * @param  Collection<int, EventAttendee>  $sideA
     * @param  Collection<int, EventAttendee>  $sideB
     * @param  array<int, int>  $scoreGroups
     * @param  array<int, array<int, true>>  $previousOpponents
     * @return array<int, array<int, int>>
     */
    private function costMatrix(
        Collection $sideA,
        Collection $sideB,
        array $scoreGroups,
        array $previousOpponents,
        int $fieldSize,
    ): array {
        $rematchPenalty = ($fieldSize ** 3) + 1;

        $matrix = [];

        foreach ($sideA as $row => $home) {
            foreach ($sideB as $column => $away) {
                $distance = ($scoreGroups[$home->id] ?? 0) - ($scoreGroups[$away->id] ?? 0);
                $rematch = isset($previousOpponents[$home->id][$away->id]);

                $matrix[$row][$column] = ($distance ** 2) + ($rematch ? $rematchPenalty : 0);
            }
        }

        return $matrix;
    }

    /**
     * Table one is the top of the field, so Games are numbered by the best rank
     * they contain.
     *
     * @param  Collection<int, EventAttendee>  $ranked
     * @param  list<array{EventAttendee, EventAttendee}>  $pairs
     * @return list<array{EventAttendee, EventAttendee}>
     */
    private function inTableOrder(Collection $ranked, array $pairs): array
    {
        $positionOf = [];

        foreach ($ranked as $position => $attendee) {
            $positionOf[$attendee->id] = $position;
        }

        usort($pairs, fn (array $a, array $b): int => min($positionOf[$a[0]->id], $positionOf[$a[1]->id])
            <=> min($positionOf[$b[0]->id], $positionOf[$b[1]->id]));

        return $pairs;
    }

    /**
     * Each slot becomes a Game, or a Bye where its second place is empty, and
     * keeps its place in the bracket. Games take tables in bracket order;
     * Byes hold no table.
     *
     * A slot with nobody in it, both Attendees due there having dropped,
     * stays empty: no Game holds it.
     *
     * @param  array<int, array{0: EventAttendee|null, 1?: EventAttendee|null}>  $slots  in bracket order
     */
    private function persistBracket(Event $event, int $roundNumber, ?Round $existing, array $slots): Round
    {
        $round = $existing ?? $event->rounds()->create([
            'number' => $roundNumber,
            'status' => RoundStatus::Draft,
        ]);

        $tableNumber = 0;

        foreach ($slots as $slot => $places) {
            $present = array_values(array_filter([$places[0], $places[1] ?? null]));

            if ($present === []) {
                continue;
            }

            [$home, $away] = [$present[0], $present[1] ?? null];

            $game = $round->games()->create([
                'table_number' => $away === null ? null : ++$tableNumber,
                'bracket_slot' => $slot,
                'is_bye' => $away === null,
            ]);

            $game->attendees()->attach(array_filter([$home->id, $away?->id]));

            if ($away === null) {
                $this->storeGameScores->awardByeWin($game);
            }
        }

        return $round;
    }

    /**
     * Games take tables in the order given. Byes hold no table.
     *
     * @param  list<array{EventAttendee, EventAttendee}>  $pairs  in table order
     * @param  list<EventAttendee>  $byes
     */
    private function persist(Event $event, int $roundNumber, ?Round $existing, array $pairs, array $byes): Round
    {
        $round = $existing ?? $event->rounds()->create([
            'number' => $roundNumber,
            'status' => RoundStatus::Draft,
        ]);

        foreach ($pairs as $index => [$home, $away]) {
            $game = $round->games()->create([
                'table_number' => $index + 1,
                'is_bye' => false,
            ]);

            $game->attendees()->attach([$home->id, $away->id]);
        }

        foreach ($byes as $attendee) {
            $game = $round->games()->create([
                'table_number' => null,
                'is_bye' => true,
            ]);

            $game->attendees()->attach($attendee->id);

            $this->storeGameScores->awardByeWin($game);
        }

        return $round;
    }
}
