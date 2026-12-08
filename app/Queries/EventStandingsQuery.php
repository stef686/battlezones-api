<?php

namespace App\Queries;

use App\Enums\PairingFormat;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventScoreType;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Standings computed from Games and their scores.
 *
 * Every Attendee appears, whether or not they have played, and Attendees on
 * equal scores share a position.
 *
 * Movement between Rounds is computed the same way rather than snapshotted:
 * a score belongs to a Game, a Game to a Round, so "where everybody stood
 * after Round 2" is this same aggregate with the later Rounds left out. A
 * stored position would have to be rewritten by every path that touches a
 * score — an Organiser's edit, a bye, a flag resolution — and the one that
 * forgets leaves an arrow pointing the wrong way for the rest of the Event.
 *
 * A Bye's Match Points are written when its Round is paired, but count only
 * once play has reached its Round (`byesAheadOfPlay()`). A Round Robin may
 * publish every Round at once, and otherwise every later Bye would be
 * credited during Round 1.
 */
class EventStandingsQuery
{
    /**
     * Where an Attendee still in a Knockout sorts: past any Round it could run.
     */
    private const STILL_IN = 65535;

    /**
     * @var Collection<int, EventScoreType>
     */
    private Collection $scoreTypes;

    private ?string $search = null;

    private ?EventScoreType $sortBy = null;

    /**
     * The last Round anybody had finished a Game in before the one being
     * played, or null where this is the first — there is nowhere to have
     * moved from until two Rounds have results in them.
     *
     * Resolved when the query is built rather than when it is constructed:
     * finding it costs a query of its own, and building a Standings query is
     * not the same thing as running one.
     */
    private ?int $previousRoundNumber = null;

    /**
     * Built on first use and shared by the Standings and their movement
     * baseline, so a Knockout's Games are read once per request.
     */
    private ?KnockoutEliminations $eliminations = null;

    private bool $previousRoundResolved = false;

    private function __construct(private Event $event)
    {
        $this->scoreTypes = $event->scoreTypes()->orderBy('display_order')->get();
    }

    public static function forEvent(Event $event): self
    {
        return new self($event);
    }

    public function search(?string $term): self
    {
        $this->search = $term;

        return $this;
    }

    public function sortBy(?EventScoreType $scoreType): self
    {
        $this->sortBy = $scoreType;

        return $this;
    }

    /**
     * @return LengthAwarePaginator<int, Standing>
     */
    public function paginate(): LengthAwarePaginator
    {
        return $this->toQuery()->paginate()->through(fn (EventAttendee $attendee): Standing => $this->toStanding($attendee));
    }

    /**
     * Every Attendee's position alone, keyed by Attendee: the ranking without
     * the members, totals or movement the full Standings carry, and without
     * their pages, for a reader that needs every Attendee's place at once.
     *
     * @return array<int, int>
     */
    public function positions(): array
    {
        return DB::query()
            ->fromSub($this->rankedTotals(), 'standings')
            ->pluck('position', 'id')
            ->map(fn (mixed $position): int => (int) $position)
            ->all();
    }

    /**
     * @return Builder<EventAttendee>
     */
    private function toQuery(): Builder
    {
        $query = EventAttendee::query()
            ->joinSub($this->rankedTotals(), 'standings', 'standings.id', '=', 'event_attendees.id')
            ->where('event_attendees.event_id', $this->event->getKey())
            ->with(['memberships.user.clubs', 'memberships.faction'])
            ->select([
                'event_attendees.*',
                'standings.position',
                'standings.eliminated_in',
                ...$this->scoreTypes->map(fn (EventScoreType $scoreType): string => "standings.{$this->column($scoreType)}")->all(),
            ]);

        $previousRound = $this->previousRoundNumber();

        if ($previousRound !== null) {
            $query->joinSub(
                $this->rankedTotals($previousRound),
                'previous_standings',
                'previous_standings.id',
                '=',
                'event_attendees.id',
            )->addSelect('previous_standings.position as previous_position');
        }

        $this->applySearch($query);

        return $this->sortBy instanceof EventScoreType
            ? $query->orderBy("standings.{$this->column($this->sortBy)}", $this->sortBy->sort_direction->value)
                ->orderBy('event_attendees.id')
            : $query->orderBy('standings.position')->orderBy('event_attendees.id');
    }

    /**
     * Attendee totals with a shared position for equal scores.
     *
     * Ranking follows `ranking_order` — Match Points before Victory Points —
     * so RANK() gives tied Attendees the same position. A Knockout ranks on
     * how far each Attendee got instead: those still in first, then by the
     * Round they were Eliminated in, latest first, with no tiebreak among
     * those out in the same Round, who never met. Totals still ride along.
     */
    private function rankedTotals(?int $throughRoundNumber = null): QueryBuilder
    {
        $ranking = $this->scoreTypes
            ->whereNotNull('ranking_order')
            ->sortBy('ranking_order')
            ->map(fn (EventScoreType $scoreType): string => "{$this->column($scoreType)} {$scoreType->sort_direction->value}")
            ->values();

        $order = match (true) {
            $this->isKnockout() => 'coalesce(eliminated_in, '.self::STILL_IN.') desc',
            $ranking->isEmpty() => 'id',
            default => $ranking->implode(', '),
        };

        return DB::query()
            ->fromSub($this->attendeeTotals($throughRoundNumber), 'totals')
            ->select('totals.*')
            ->selectRaw("RANK() OVER (ORDER BY {$order}) as position");
    }

    /**
     * Every Attendee's totals, optionally as they stood at the end of a Round.
     *
     * The Round cap is applied to the join rather than as a `where`, so an
     * Attendee who had played nothing by then still appears, on zero, instead
     * of dropping out of the ranking and reading as having climbed into it.
     */
    private function attendeeTotals(?int $throughRoundNumber = null): QueryBuilder
    {
        $totals = DB::table('event_attendees')
            ->leftJoin('game_scores', function ($join) use ($throughRoundNumber): void {
                $join->on('game_scores.event_attendee_id', '=', 'event_attendees.id');

                $join->whereNotIn('game_scores.game_id', $this->byesAheadOfPlay());

                if ($throughRoundNumber !== null) {
                    $join->whereIn('game_scores.game_id', $this->gameIdsThroughRound($throughRoundNumber));
                }
            })
            ->where('event_attendees.event_id', $this->event->getKey())
            ->groupBy('event_attendees.id')
            ->select('event_attendees.id')
            ->selectRaw($this->eliminatedInColumn($throughRoundNumber));

        foreach ($this->scoreTypes as $scoreType) {
            $totals->selectRaw(
                'coalesce(sum(case when game_scores.event_score_type_id = ? then game_scores.value end), 0) as '.$this->column($scoreType),
                [$scoreType->getKey()],
            );
        }

        return $totals;
    }

    /**
     * The Round each Attendee was Eliminated in, as a column: null for one
     * still in, and for every Attendee outside a Knockout. The ids and Round
     * numbers are integers worked out here, so they are written in rather
     * than bound.
     */
    private function eliminatedInColumn(?int $throughRoundNumber): string
    {
        $eliminatedIn = $this->isKnockout()
            ? $this->eliminations()->through($throughRoundNumber)
            : [];

        if ($eliminatedIn === []) {
            return 'null as eliminated_in';
        }

        $cases = collect($eliminatedIn)
            ->map(fn (int $round, int $attendeeId): string => 'when '.(int) $attendeeId.' then '.(int) $round)
            ->implode(' ');

        return "case event_attendees.id {$cases} else null end as eliminated_in";
    }

    private function eliminations(): KnockoutEliminations
    {
        return $this->eliminations ??= new KnockoutEliminations($this->event, $this->scoreTypes);
    }

    private function isKnockout(): bool
    {
        return $this->event->pairing_format === PairingFormat::Knockout;
    }

    /**
     * The Byes in Rounds play has not reached: every Round after the current
     * one, Drafts included, or every Round while none is Live. Their Match
     * Points were written when they were paired, but nobody has had the Bye
     * yet.
     */
    private function byesAheadOfPlay(): QueryBuilder
    {
        return DB::table('games')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $this->event->getKey())
            ->where('rounds.number', '>', $this->event->currentRound()->number ?? 0)
            ->where('games.is_bye', true)
            ->select('games.id');
    }

    /**
     * The Games played up to and including a Round.
     */
    private function gameIdsThroughRound(int $number): QueryBuilder
    {
        return DB::table('games')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $this->event->getKey())
            ->where('rounds.number', '<=', $number)
            ->select('games.id');
    }

    /**
     * The Round the movement is measured from: the one before the latest that
     * anybody has finished a Game in.
     *
     * Read from scores rather than from a status, because a Round has no
     * completed state to read and a stored one can disagree with the results
     * it claims to summarise. Measured from the Round before the latest scored
     * one rather than from that one, so an Event mid-Round shows how it stood
     * going into the Round being played rather than an arrow against itself.
     */
    private function previousRoundNumber(): ?int
    {
        if (! $this->previousRoundResolved) {
            $this->previousRoundNumber = $this->roundBeforeTheLatestScoredOne();
            $this->previousRoundResolved = true;
        }

        return $this->previousRoundNumber;
    }

    private function roundBeforeTheLatestScoredOne(): ?int
    {
        $scored = DB::table('rounds')
            ->join('games', 'games.round_id', '=', 'rounds.id')
            ->join('game_scores', 'game_scores.game_id', '=', 'games.id')
            ->where('rounds.event_id', $this->event->getKey())
            ->whereNotIn('games.id', $this->byesAheadOfPlay())
            ->distinct()
            ->orderByDesc('rounds.number')
            // Only the latest two matter, and an Event that has run all day
            // has no reason to hand every Round number back to read one.
            ->limit(2)
            ->pluck('rounds.number');

        return $scored->count() < 2 ? null : (int) $scored[1];
    }

    /**
     * @param  Builder<EventAttendee>  $query
     */
    private function applySearch(Builder $query): void
    {
        if (blank($this->search)) {
            return;
        }

        $term = '%'.$this->search.'%';

        $query->where(function (Builder $query) use ($term): void {
            $query->where('event_attendees.name', 'like', $term)
                ->orWhereHas('memberships.user', fn (Builder $query) => $query->where('users.name', 'like', $term))
                ->orWhereHas('memberships.faction', fn (Builder $query) => $query->where('factions.name', 'like', $term))
                ->orWhereHas('memberships.user.clubs', fn (Builder $query) => $query->where('clubs.name', 'like', $term));
        });
    }

    private function toStanding(EventAttendee $attendee): Standing
    {
        $scores = $this->scoreTypes->map(fn (EventScoreType $scoreType): array => [
            'value' => number_format((float) $attendee->getAttribute($this->column($scoreType)), 2, '.', ''),
            'scoreType' => $scoreType,
        ])->values();

        $previous = $attendee->getAttribute('previous_position');
        $eliminatedIn = $attendee->getAttribute('eliminated_in');

        return new Standing(
            position: (int) $attendee->getAttribute('position'),
            attendee: $attendee,
            scores: $scores,
            previousPosition: $previous === null ? null : (int) $previous,
            eliminatedInRound: $eliminatedIn === null ? null : (int) $eliminatedIn,
        );
    }

    private function column(EventScoreType $scoreType): string
    {
        return "score_{$scoreType->getKey()}";
    }
}
