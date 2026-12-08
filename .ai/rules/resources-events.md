---
paths:
  - 'app/Http/Resources/Events/**'
---

# Resources Events

## One Score Type leads a Game listing, and the API decides which
An Event can be scored on any number of columns; a listing of Games has room for one number per team. `EventScoreType.is_primary` marks which, and `Event::primaryScoreType()` resolves it: the marked column, else the first non-derived one by display order, else the first. A derived column (Match Points, worked out from the result) loses to the score actually played for.

Resources send `is_primary` per column already resolved, so exactly one column carries `true` however the Event was set up. Do not send the raw flag and leave the client to fall back — the SPA filters on it (`listedColumns` in `frontend/src/api/rounds.ts`) and a Round with none marked would list no scores at all.

The one exception is `EventScoreTypeResource`, which the Event format screen edits against: it sends the raw `is_primary` on purpose, because the flag an Organiser toggles must be the flag stored. It also sends `is_scored` (from `withExists('scores')`) — whether any Game has been scored under the column, which is what a removal is refused on. See `docs/adr/0005-score-types-are-replaced-as-one-ordered-set.md`.

## What a flag says is for Organisers; that there is one is for everybody
`GameDetailResource` sends `result.is_flagged` to every reader, and `result.flag` (`reason`, `flagged_by`, `flagged_at`, or null) only when `isOrganisedBy($request->user('sanctum'))`. Everyone else gets no `flag` key. The gate matters because My game answers in the same shape and Players read it. Every endpoint answering with a Game loads `GameDetailResource::RELATIONS`, which includes `openResultFlag.flaggedBy`, so do not hand-write a fresh list.

## A Knockout Game says who goes through; the client never works it out
`GameDetailResource` sends `advancing` on every Knockout Game and null in any other format: `attendee_id` (`Game::goesThroughId()`), `needs_choice` (played and level on every ranked Score Type, `Game::isLevel()`) and `is_choice_open` (needs a choice and the next Round is not paired, or is a Draft with no results, which a change would pair again). `is_winner` stays the Result's verdict, so a level Game shows no winner even once someone is named. `GameView` shows the block only when `needs_choice`, and offers the choice to an Organiser (`organiserMayChange`) only while `is_choice_open`.

## A Swiss Draft tells its Organisers where each Attendee stands
`RoundDetailResource` sends `attendees[].standing` (`position`, `is_shared`) only to an Organiser, only on a Draft Round numbered above 1, and only where `PairingFormat::pairsFromStandings()` (Swiss) — the one format whose Pairing is checked against the Standings. It is sent whether or not `standings_visible` is on: the setting hides Standings from Players, not from whoever pairs the Round. Everyone else gets no key, and the ranking query is not run for them. It comes from `EventStandingsQuery::positions()`, every Attendee's position in one unpaginated query, so a place is never lost to a page edge and a tie is counted across the whole field.
