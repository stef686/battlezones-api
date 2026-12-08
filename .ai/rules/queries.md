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

## A Knockout ranks on how far each Attendee got, not on its totals
`EventStandingsQuery` swaps the `RANK()` order for a Knockout: `coalesce(eliminated_in, STILL_IN) desc`, so everyone still in shares the top and everyone else ranks by the Round they went out in, latest first, sharing a position with no tiebreak (they never met). `eliminated_in` comes from `KnockoutEliminations`, worked out in PHP from the Games (`Game::goesThroughId()`, so a named choice on a level Game counts and an unnamed one leaves both still in; a Dropped Attendee goes out in the Round after their last Game) and written into the totals subquery as a `CASE` of integers. The movement baseline runs the same with the Round cap. Totals still ride along and `sort_by` still reorders; Swiss and Round Robin are untouched. Do not try to express the elimination in SQL: who went through is the ranking order plus the Organiser's choice, and `goesThroughId()` is the one place that knows it. The pulse's standings stamp watches `games.updated_at` too for a Knockout, since naming who goes through moves Standings without touching a score.
