# A Round Robin's schedule is derived, not stored

A Round Robin pairs every Attendee against every other exactly once, on a fixed schedule built by
the circle method (`App\Services\RoundRobinSchedule`): the first entrant stays put while the rest
rotate one place a Round. An even field of N takes N−1 Rounds; an odd field is padded with an empty
seat and takes N, each Attendee sitting out exactly one Round on a Bye. The schedule is fixed by
the field as it stands when Round 1 is paired, ordered by id.

Pairing as you go, the way Swiss does, is deliberately not used: a greedy "pair anyone you have
not met" can run out of legal pairings before everyone has met.

## The decision

The schedule is **never written down**. Whenever a Round is generated or paired again,
`GenerateRoundPairings` recomputes Round k from the Round 1 field — the Attendees in Round 1's
Games, Byes included — and writes only that Round's Games.

- **Same input, same schedule.** The circle method is deterministic, so the same field in the same
  order always yields the same Rounds. Pair again on Round k re-derives exactly the same Games.
- **Nothing to keep in step.** A schedule table would be a second copy of a fact the Round 1
  Games already hold. Every path that changes the field — entering while Round 1 is a Draft,
  pairing Round 1 again, a later Drop — would need a writer that kept it in step, and the one that
  was missed would silently pair a Round from a stale schedule.

## Consequences

- **Round 1 is special.** Pairing Round 1 reads the field as it stands (Dropped Attendees left out),
  so an entry made while Round 1 is a Draft is taken in by Pair again. Every later Round reads the
  Round 1 field instead, whoever has entered or dropped since.
- **The field is fixed once Round 1 is Live.** Nobody can enter — Players and Organisers alike
  (`Event::fieldIsFixed()`, checked by `EventPolicy::register` and again inside
  `RegisterAttendee`'s transaction) — because a newcomer has no slot in a schedule that already
  exists. While Round 1 is a Draft its field can still change; once Live it cannot.
- **Swaps are refused.** Every Game is a slot in the schedule, so exchanging opponents would make
  two Attendees meet twice and keep another two apart.
- **Standings play no part in who meets whom.** They still rank the Event as for every format.
- **`round_count` says how many Rounds are played; the schedule says who meets whom.** Round k
  plays schedule slot ((k − 1) mod S) + 1, S being the schedule's length, so a smaller count stops
  part way through and a larger one starts the schedule again from its beginning (#274) — a double
  Round Robin and beyond, a count that is not a multiple of S stopping part way through the later
  pass. Pairs meeting again in a later pass is the plan, so the Round screen does not flag it as a
  rematch (`PairingFormat::flagsRematches()`). Still nothing is stored: the repeat is the same
  derivation with the slot wrapped.
- **Without a round count, the Event plays the schedule once,** and generating past its end is
  refused with "Every Attendee has met every other." The length is then known only once Round 1
  exists: `Event::plannedRoundCount()` counts the Round 1 field, and is null before. With a round
  count it is that count from the start.
- **A Drop is applied to the derived Round, never to the schedule.** The schedule keeps every
  Attendee of the Round 1 field, Dropped or not, so nobody else's slots move. When Round k is
  paired, each scheduled Game with a Dropped Attendee becomes a Bye for the opponent it strands
  (Match Points awarded on generation, as for any Bye), and a Bye the schedule gave a Dropped
  Attendee goes to nobody, so a Round may hold several Byes. `dropped_at` is read each time a Round
  is paired, so an un-Drop restores the Attendee's slots from the next Round paired, and pairing a
  Draft again picks up a Drop or un-Drop made since. Rounds already generated are not touched,
  except as below.
- **Opposed Allegiances extend the derivation rather than replace it (#276).** Where the Event
  opposes Allegiances, no Game may sit two Attendees of one side together, so the circle method is
  not used. `App\Services\OpposedRoundRobinSchedule` derives a cross-Allegiance schedule from the
  Round 1 field's two sides, each in id order: the smaller side stays in place while the larger
  rotates one seat a Round, so in Round k the smaller side's i-th Attendee meets the larger side's
  ((i + k − 1) mod L)-th. Every Loyalist meets every Traitor exactly once in L Rounds, L being the
  larger side's size; each Round has as many Games as the smaller side, and the rest of the larger
  side sit out on Byes (5 Loyalists against 3 Traitors: 5 Rounds of 3 Games, each Loyalist with 2
  Byes). Equal sides play without Byes. A badly unbalanced field means many Byes; that is the
  Organiser's field to fix. A missing or one-sided Allegiance is refused, as in Swiss, and so is a field
  whose Attendees left standing are all on one side, since every Game left would be a free Bye.
  Allegiance can still change while Round 1 is a Draft, so publishing refuses a Round that no longer
  keeps the sides (`Event::roundKeepsTheSides()`): any Game now one side against itself, and for an
  opposed Round Robin's Round 1, any difference from the Round its sides now give. Pair again first.
  Once Round 1 is Live the API freezes Allegiance, so the sides cannot shift under the schedule. An
  admin can still change one in Filament, as a repair; doing so re-sides every later Round and is the
  admin's to answer for. Still nothing is
  stored, and repeating past the schedule and Drops work exactly as above: Round k plays slot
  ((k − 1) mod L) + 1, and a Drop turns each scheduled Game it empties into a Bye for the opponent.
- **Publish all puts every Round Live at once, and a Drop then rewrites the Rounds ahead (#277).**
  An Organiser may publish a Round Robin's whole schedule while Round 1 is a Draft or at any point
  after (`PublishAllRounds`): the latest Round is published under the usual checks, and every Round
  left up to `plannedRoundCount()` is paired from the schedule and published with it, skipping the
  results gate, because Round Robin pairings never depend on results, and the Draft review, because
  Round 1's review covered the field they follow from. Those Rounds exist before anyone can play
  them, so waiting for the next Round to be paired would leave a Dropped Attendee's Games standing.
  Instead `FollowDropThroughLiveRounds` rewrites each Live Round after the current one as pairing it
  now would give it: a Game of the Dropped Attendee with no Result becomes a Bye for the opponent
  it strands, Match Points awarded at once, and a Bye of their own goes. An un-Drop puts each
  scheduled Game back, re-derived from the schedule, unless somebody has entered a score on the Bye
  it became. The current Round is left alone, as a Drop leaves any Round being played, and a Game
  with a Result is never touched, so nothing anybody has played or seen settled moves. A Game
  turned into a Bye frees its table rather than renumbering the Round's other tables, which
  Players may already have seen. Still nothing about the schedule is stored: the rewrite is the
  same derivation, applied to Rounds that already exist. With several Rounds Live, only the latest
  may be unpublished, so no Draft opens between Live Rounds.
