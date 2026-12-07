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
- **The length is known only once Round 1 exists.** `Event::plannedRoundCount()` counts the Round 1
  field to give the schedule's length, or `round_count` where that is smaller; before Round 1 it is
  null. `round_count` remains an optional ceiling: a smaller one stops part way through, and
  generating past the schedule's end is refused with "Every Attendee has met every other."
- **A Drop is applied to the derived Round, never to the schedule.** The schedule keeps every
  Attendee of the Round 1 field, Dropped or not, so nobody else's slots move. When Round k is
  paired, each scheduled Game with a Dropped Attendee becomes a Bye for the opponent it strands
  (Match Points awarded on generation, as for any Bye), and a Bye the schedule gave a Dropped
  Attendee goes to nobody, so a Round may hold several Byes. `dropped_at` is read each time a Round
  is paired, so an un-Drop restores the Attendee's slots from the next Round paired, and pairing a
  Draft again picks up a Drop or un-Drop made since. Rounds already generated are not touched (#277
  extends this to Live Rounds without results).
- Later slices extend the derivation rather than replace it: a Round Robin played past its
  schedule (#274) and opposed Allegiances (#276).
