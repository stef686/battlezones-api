# One general `PATCH /events/{event:slug}`, with an explicit field policy

Until now an Event could not be edited at all: `routes/api/events.php` had no create or update
route, and every controller in it is single-action. Adding a Banner forced the question, and we
chose a **general** `PATCH /events/{event:slug}` taking a JSON body of Event fields, rather than a
family of single-purpose endpoints, so that an Organiser can fix a wrong name, venue or date
without a new route per field.

The generality is bounded by an explicit field policy, and that policy — not the endpoint — is the
decision worth remembering.

## Field policy

**Accepted:** `name`, `description`, `venue_name`, `venue_address`, `venue_city`, `venue_country`,
`starts_at`, `ends_at`, `registration_closes_at`, `max_attendees`.

**Accepted only while the Event has no Attendees** (amended, see below): `game_system_id`,
`attendee_size`.

**Refused, deliberately:**

- `slug` — the Event's public identity. It is in every Invite email, every shared link and every
  SPA route. Changing it silently breaks credentials already in people's inboxes.
- `status` — it drives visibility and what an Event takes, not presentation. It needs its own
  transitions with their own rules, not a field in a settings form.
- `pairing_format` was refused here too, until the amendment below.

## Amendment: the shape of an Event is editable until the first entry

`game_system_id` and `attendee_size` were both refused unconditionally. The Event format screen
gives an Organiser the shape of their own Event, so both are now accepted **while no Attendee has
entered**, and carry the same loud `prohibited` refusal the moment one has — each with a message
naming the reason rather than the generic one.

The line is drawn at the first entry, and at nothing else:

- Before it, nothing has been built at the old party size, so there is no Attendee to leave the
  wrong shape for its own Event — the original reason `attendee_size` was refused.
- Before it, no Player has chosen a Faction, and every Faction belongs to a Game System, so
  changing the system cannot strand a choice already made.

The gate is the presence of Attendees alone, **regardless of the Event's status**: a published
Event nobody has entered is as safe to reshape as a draft, and a draft with an Attendee is not.
Status is a poor proxy for the thing that actually matters.

`attendee_size` is validated 1–8 and `game_system_id` must exist. Neither field is migrated when it
changes: the gate exists precisely so that no migration is needed.

The Banner is not in the list either: PHP does not populate `$_FILES` for `PATCH` bodies, so it has
its own multipart route (`POST`/`DELETE /events/{event:slug}/banner`). See ADR 0003.

## Amendment: the timezone is editable until the first Schedule block

Organisers now create their own Events (issue #134), choosing a timezone at creation. Until then
`timezone` was set only by admins and defaulted to UTC, so a wrong choice had no fix outside
Filament. `timezone` is now accepted **while the Event has no Schedule blocks**, and `prohibited`
once it has one, with a message naming the reason.

The line is drawn at the first block because blocks store absolute timestamps and derive their day
from the Event's timezone: changing the zone under an existing schedule would silently move blocks
onto different days. Before the first block, nothing is anchored to the old zone. The value must be
an IANA identifier from `DateTimeZone::listIdentifiers()`, on create and PATCH alike, and
`GET /timezones` serves that same list for the SPA's picker. The browser's own list is not used:
browsers take zone names from CLDR, which keeps old names (`Asia/Calcutta` for `Asia/Kolkata`), and
whether the server knows those depends on how its PHP was packaged (Ubuntu 24.04 moved them to
`tzdata-legacy`). The wizard maps the browser's zone to its current name before defaulting to it.

## Amendment: the Event Colour is always editable

`colour` (the Event Colour, a `#rrggbb` hex or null) is accepted unconditionally. It is
presentation only: nothing is computed from it, nothing is built against it, and no credential or
link carries it, so there is no state at which changing it strands anything.

## Amendment: the pairing format is editable until the first Round

`pairing_format` was refused outright, so an Organiser who picked the wrong format in the wizard
had to ask an admin. It is now accepted, from any Organiser, **while the Event has no Rounds at
all**, and `prohibited` once one exists, with "Pairing format can't change once a round has been
paired." Only an available format is accepted, as at creation.

The line is drawn at the first thing built against the old value, as for `attendee_size` and
`timezone`: the first Round. A Draft Round counts, because it was paired under the old format, and
a Round Robin's schedule or a Knockout's bracket is read from Round 1. Before it, nothing has been
paired, so nothing is stranded.

A format cannot hold every setting another can: a Knockout takes no round count and cannot oppose
Allegiances (a Round Robin could not oppose them either, until #276 built it). Creation refuses those combinations,
but the PATCH does not edit settings, so refusing the switch would leave the Organiser stuck again.
A change of format instead **clears the settings the new format cannot hold**
(`EventSettings::fitFor()`, applied by the Event model on save so the admin panel does it too), and
the Format screen says what will be cleared before saving.

The check races the first pairing, so both sides take the Event's row lock: the PATCH asks again for
Rounds under it, and pairing reads the format under it. Entering takes that lock first as well, so
an entry and a first pairing always lock in the same order and cannot deadlock.

## Amendment: the Registration Mode is always editable

`registration_mode` (`open` or `invite_only`) is accepted unconditionally, in every status the
PATCH takes — Draft included, so an Organiser can make an Event Invite only before publishing it.
It governs who may enter **from now on**, never who is already in: switching to Invite only leaves
every Attendee where they are, and switching back to Open restricts nothing. So, like the Event
Colour, there is no state at which changing it strands anything. An Organiser who wants someone out
deletes their Attendee; Organisers may always enter people, whatever the mode.

## Amendment: whether a Random Event avoids Rematches is always editable

`settings.avoids_rematches` is accepted at any time, from any Organiser, for a Random Event, and
refused for every other format, including when the same request changes the format away from
Random. It is the only setting the PATCH takes: `settings` is `array:avoids_rematches`, so any other
key is refused, and the value is laid over the Event's stored settings rather than replacing them.

It governs only Rounds paired from then on and touches nothing already played, so, like the Event
Colour, there is no state at which changing it strands anything. A Draft Round keeps the pairing it
was given until the Organiser pairs it again. Turned off, a Random Event is paired purely by chance
and Attendees may meet again; Byes still follow the Bye rule. On is the default at creation and for
every Random Event stored before the setting existed. Only Random offers the choice: Swiss avoids
Rematches by its nature, and a Round Robin or a Knockout cannot make one by construction (bar a
Round Robin played past its schedule, which meets again on purpose). A change of format keeps the
value, since only Random reads it.

## Consequences

- **Moving an Event's dates does not move its Schedule blocks.** `EventScheduleBlock` stores
  absolute `starts_at`/`ends_at` timestamps and derives its day from them, by design. If an
  Organiser shifts an Event from 14–15 March to 21–22 March, the blocks stay where they were and
  the Organiser must move them. This is chosen, not overlooked: a venue change often affects only
  one day, and silently shifting every block by the delta would corrupt a schedule that was right.
- `max_attendees` below the current `attendees_count` is rejected by validation rather than
  accepted and allowed to over-fill the Event.
- The endpoint is authorised by the existing `EventPolicy::organise`.
- Do not extend the accepted list without revisiting this file. The refuse list is the point.
