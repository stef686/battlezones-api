---
paths:
  - 'app/Queries/**'
---

# Queries

## Standings are computed, never stored
`EventStandingsQuery` aggregates `game_scores` per Attendee and ranks with MySQL `RANK()` over `ranking_order` (Match Points, then Victory Points). There is no `event_standings` table any more — do not reintroduce one or cache the result: every new write path that touches a score (organiser edit, bye entry, flag resolution) would have to remember to recalculate, and the one that forgets leaves Standings wrong mid-event. `?sort_by` reorders the list only; `position` always reports the true rank.

## Position movement is computed with a round cap, not snapshotted
Standings movement ("up 2 since last round") does NOT need a stored snapshot, and must not get one — the no-stored-standings rule covers it. A score belongs to a game and a game to a round, so "where everybody stood after round N" is the same aggregate with `game_scores.game_id` limited to games in rounds numbered <= N. `EventStandingsQuery` joins a second ranked subquery for that and exposes `previous_position`; `Standing::movement()` turns it into places gained.

Two details that are load-bearing: the round cap goes on the join, not a `where`, so an attendee who had played nothing by then still ranks (on zero) instead of dropping out and reading as a climber; and the baseline round is found from `game_scores` existing, never from a round status — `RoundStatus` has no completed state on purpose. Movement is null until two rounds have scores, which draws no arrows rather than a table of dashes.

## A Bye counts once play reaches its Round
A Bye's Match Points are written when its Round is paired, but `EventStandingsQuery` leaves out every Bye in a Round after the current one (`byesAheadOfPlay()`, every Round while none is Live), both from the totals and from finding the movement baseline. A Round Robin may publish every Round at once (`PublishAllRounds`), so counting them would credit every later Bye during Round 1 and measure movement from the last Round. Do not move the award to "when the Round becomes current" instead: a Round played ahead can be skipped over, and its Byes would never be awarded.

## A Knockout ranks on how far each Attendee got, not on its totals
`EventStandingsQuery` swaps the `RANK()` order for a Knockout: `coalesce(eliminated_in, STILL_IN) desc`, so everyone still in shares the top and everyone else ranks by the Round they went out in, latest first, sharing a position with no tiebreak (they never met). `eliminated_in` comes from `KnockoutEliminations`, worked out in PHP from the Games of Live Rounds only (`Game::goesThroughId()`, so a named choice on a level Game counts and an unnamed one leaves both still in; a Dropped Attendee goes out in the Round after their last Game, and a Draft Round already pairing them does not count as played) and written into the totals subquery as a `CASE` of integers. It loads the Games once, takes the query's own Score Types, and is memoised on the query, so `through()` serves both the Standings and the movement baseline; do not go back to a static that loads per call. In the baseline a Drop counts only for a team with no Game after the capped Round, since `dropped_at` is read as it stands now and a team that played on had not dropped yet. Totals still ride along and `sort_by` still reorders; Swiss and Round Robin are untouched. Do not try to express the elimination in SQL: who went through is the ranking order plus the Organiser's choice, and `goesThroughId()` is the one place that knows it. For a Knockout the pulse's standings stamp also watches Games carrying a choice (`advancing_attendee_id` set) and the Event's Attendees, since naming who goes through and a Drop or Undrop each move Standings without touching a score; any other Game edit, such as a swap, is left alone.
