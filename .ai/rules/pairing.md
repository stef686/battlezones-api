---
paths:
  - app/Actions/Events/GenerateRoundPairings.php
  - app/Services/RoundRobinSchedule.php
  - app/Services/HungarianMatcher.php
  - app/Actions/Events/SwapRoundPairings.php
---

# Pairing

## Standings for pairing are summed from Game Scores, not read from `event_standings`
`GenerateRoundPairings` ranks the field by aggregating `game_scores` over the Event's Rounds in one query. It does not read `EventStanding` rows, which are still written by hand and can be stale or absent. When computed standings land, both should come from the same place — until then, do not "simplify" the action into reading `event_standings`, or pairing silently starts using numbers nobody refreshed.

Score *groups* come from the leading ranking Score Type only (Match Points), while rank order uses every ranking Score Type in `ranking_order` precedence. Grouping on the full tuple would put two Attendees on the same record in different groups over a Victory Point margin, and every Game would then look like a pair-down.

## Byes are exempt from the results gate and carry no scores
Generation is blocked when any Attendee in the previous Round has no `game_scores` row, but Games with `is_bye` are skipped: nothing was contested, and a Bye's Match Points are derived from `is_bye` rather than submitted. `GenerateRoundPairings` awards the Bye its Match Points the moment it creates the Game, via `StoreGameScores::awardByeWin()`, so the Attendee ranks correctly straight away; only the Victory Points wait on an Organiser. Do not "fix" the gate by requiring Bye results — it would block the next Round on a score no one can submit.

## A Bye's auto-awarded Match Points are not results
A Round has results (`Round::hasResults()`) when any score exists on a non-Bye Game, or when somebody has entered a score on a Bye: any submitted (non-`is_derived`) Score Type, e.g. Victory Points. The Match Points `awardByeWin()` writes at generation do not count. Counting them would mean every Round containing a Bye "has results" from the moment it exists, so it could never be unpublished with nothing played. Do not go back to "any `game_scores` row on the Round".

## Pairing a Draft Round again deletes its Games before reading the field
`GenerateRoundPairings::regenerate()` pairs the latest Draft Round again in place: same Round row, id, number and schedule block, fresh Games. It locks the Round, re-checks Draft / latest / no results under the lock, deletes the Games, then runs the same `pair()` as generation into the existing Round. The delete must come before the field is read: otherwise `scoreTotals()` counts the old Bye's Match Points, `previousOpponents()` treats the old pairings as rematches, and `attendeesGivenByes()` counts the old Bye as given. Any refusal rolls the transaction back, so the old pairing survives. `guardTheRoundBefore()` takes the Round number being paired and checks the Round below it, so it serves both paths; do not go back to "the latest Round", which would be the Draft being paired again.

## The rematch penalty is computed, not a magic number
The cost matrix is squared score-group distance plus a rematch penalty of `fieldSize ** 3 + 1`. That is large enough to dominate every possible arrangement of the rest of the matrix, so a rematch is never chosen while any alternative exists, and finite so that a genuinely stuck field still returns a pairing to be flagged. Replacing it with a fixed constant breaks the first property on large fields.

## Events that do not oppose Allegiances are paired by folding the ranked field
Matching within one set is general graph matching (blossom), which is not implemented. `divide()` instead splits the ranked field top-half against bottom-half so the graph stays bipartite and the Hungarian solve remains exact. The fold is the classic Swiss arrangement, but it does restrict the solution space: two top-half Attendees can never meet, however cheap that pairing would be.

## A swap exchanges the second Attendee of each Game
`SwapRoundPairings` keeps each Game's first Attendee (pivot order) and exchanges the second. Under an opposed-allegiance Event that is what keeps both Games opposed; the alternative recombination pairs like against like. Do not add a free-form "put this team against that team" endpoint — it is a different feature with a different guard set. Swapping with a Bye moves the Bye instead, and the incoming bye Attendee must be on the majority Allegiance or the Round cannot be paired.

## A Round Robin is read off a schedule derived from the Round 1 field
`GenerateRoundPairings::pair()` branches on `pairing_format` before any ranking: a Round Robin never reaches the matcher. `RoundRobinSchedule` (circle method) gives Round k's Games and Byes from a field in id order. Round 1 reads the live field (Dropped left out), so Pair again on a Draft Round 1 takes in a newcomer; every later Round reads `roundOneField()`, the Attendees in Round 1's Games, Byes included. Nothing about the schedule is stored (ADR 0007) — do not add a schedule table, and do not read later Rounds from the live field, or one entry slipped in after Round 1 reshuffles every Round still to come. Round k plays slot ((k − 1) mod S) + 1: `RoundRobinSchedule::round()` wraps by itself, so a `round_count` past the schedule meets the same pairs again (#274) and `guardRoundCount()` is the only ceiling. Without a `round_count` the Event plays one pass, and generating past `RoundRobinSchedule::length()` is refused (`CannotGeneratePairings::scheduleComplete()`). Rematches are intended there, so `RoundDetailResource` asks `PairingFormat::flagsRematches()` before running `rematchGameIds()`. A Drop never changes the schedule: `withoutTheDropped()` applies it to the derived Round, turning each scheduled Game with a Dropped Attendee into a Bye for the opponent it strands and dropping a Bye scheduled for a Dropped Attendee, so a Round can hold several Byes. With fewer than two Attendees left standing, a Round is refused (`tooFewAttendees()`), as in Swiss. That check comes after the schedule-length check. Do not take the Dropped out of the field the schedule is built from — every other Attendee's slots would shift. Tables follow schedule order, not rank. `SwapRoundPairings` refuses a Round Robin outright (`CannotSwapPairing::followsSchedule()`).

The field is fixed once Round 1 is Live: `Event::fieldIsFixed()` refuses entry for Organisers too, in `EventPolicy::register` and again under `RegisterAttendee`'s transaction (`ensureFieldIsOpen()`). Entries stay open while Round 1 is a Draft, so `PublishRoundController` refuses a Round Robin's Round 1 unless `Event::roundOnePlacesTheField()` (its Games place exactly the non-Dropped Attendees), 422 `CannotPublishRound::fieldChanged()`, sending the Organiser to Pair again. Both sides take Round 1's row with `lockForUpdate()` — `ensureFieldIsOpen()` and publish — so an entry and a publish serialise; do not drop either lock, or an entry read before publish commits lands after it, outside every Game. `Event::plannedRoundCount()` gives `round_count` where one is set, otherwise the schedule's length from the Round 1 field size (null before Round 1 exists), and is sent as `round_count` on the single-Event read. `hasCompletedEveryRound()` counts against it, so a Round Robin left without a round count still completes and opens Favourite Opponent voting.
