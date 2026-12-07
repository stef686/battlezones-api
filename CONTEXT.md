# Battlezones

A platform for running tabletop wargaming events — registration, pairings, results, and standings — alongside the community features (galleries, conversations, follows) that surround them.

## Language

**User**:
The platform account a person signs in with. One User may be a Player in many Events and an Organiser of others; neither is a property of the User itself.
_Avoid_: Account (in code), member, profile

**Event**:
A single competition run by an organiser, identified publicly by its slug. Every piece of competition data belongs to exactly one Event. An Event is Draft from creation until it is published, and only its Organisers can see a Draft: to everyone else it does not exist. A published Event may later be Cancelled, which is final; it is then no longer listed, but anyone holding its link can still open it and see that it was called off. Nothing in a Cancelled Event can change: it stands as a record of what was there. A Draft is being set up: nobody can enter it, be added to it, or be invited into it until it is published. Its Rounds are seen by everyone only once the Event is under way or has been Cancelled, but by its Organisers always.
_Avoid_: Tournament, comp

**Attendee**:
The competing unit within an Event. An Attendee is a party of one or more Players — one for a singles event, two for a doubles event — and is what gets paired, scored, and ranked.
_Avoid_: Team, entrant, participant, competitor
_Except_: Player-facing copy calls a Player's own Attendee "my team" (the nav chip, `MyTeamView`, the `my-team` route), because that is the word Players use at a venue. Attendee remains the term everywhere else — API, models, resources, docs — and no code should be renamed to match the copy.

**Drop**:
An Organiser marking an Attendee as having left the Event part-way through. A Dropped Attendee is not paired in any Round decided after the Drop, but everything already played stands: their Games, scores, and Standing remain, and they still appear in Standings marked as Dropped. An Organiser can reverse a Drop, and the Attendee is paired again from the next Round. Players cannot drop themselves.
_Avoid_: Withdraw, retire, remove (removing an Attendee is deleting it, which a Drop is not)

**Player**:
A person taking part in an Event, as a member of exactly one Attendee. Factions and army lists belong to the Player, not the Attendee.
_Avoid_: Attendee, member, user (a User is the platform account; a Player is that account's presence at an Event)
_Except_: The account drawer heads the Events a User competes in "Player". That is copy grouping destinations, not a platform-wide role — there is no global Player status and no code should model one.

**Organiser**:
A User trusted to run an Event — publishing Rounds, correcting results, opening Polls, and reading tallies. One Organiser leads and may appoint the others; whoever creates an Event is its lead, and only the lead may publish it or call it off. An Organiser need not compete; one who does is also a Player in that Event, so their corrections are recorded against their name rather than forbidden.
_Avoid_: TO, admin (an admin runs the platform; an Organiser runs one Event), host
_Except_: The account drawer heads the Events a User organises "Organiser". That is copy, not a platform-wide role — every User sees it, and no code should gate on or model a global Organiser status.

**Round**:
One numbered stage of an Event in which every Attendee plays at most one Game. A Round is Draft while only organisers can see its Games, and Live once Players can. Live is a latch — earlier Rounds stay Live as later ones are published. The current Round is the earliest Live one still waiting on results, or the last Live one once every Live Round is done; ordinarily only one Live Round is unfinished, but a Round Robin may publish every Round at once.
_Avoid_: Session, leg

**Game**:
A single contest between Attendees within a Round, assigned a table number.
_Avoid_: Match, matchup, fixture

**Result**:
The scores of one Game: a value for every submitted Score Type, for every Attendee in it. A Result is whole or absent — never partial — and its derived scores are worked out from it rather than entered. It is submitted once, by a Player in the Game or by an Organiser; whoever submits first closes the Game to further submissions.
_Avoid_: Score (for the whole Game), scoreline, report

**Correction**:
An Organiser's change to a Result already submitted. Only an Organiser corrects; a Player who disagrees with a Result flags it instead. Entering the first Result on a Game is a submission, not a Correction, even when an Organiser does it.
_Avoid_: Edit, amendment, override

**Bye**:
A Game with a single Attendee, created when an Event's Attendee count leaves someone unpairable. It counts as a win, and its Result is entered by an organiser rather than submitted by Players. In Swiss and Random it goes to the lowest placed Attendee in Standings who has not yet had one, chosen by chance among any tied there; nobody has a second until everyone has had one.
_Avoid_: Ghost game, walkover

**Pairing**:
The act of deciding which Attendees meet in a Round, and the resulting assignment. Not a stored noun distinct from Game. A Draft Round can be paired again, replacing its Games with a fresh Pairing of the field as it stands; the Round itself, its number and its place in the schedule remain. A Round with results cannot be paired again.
_Avoid_: Draw, matchmaking; discard, reset or repair (for pairing a Draft Round again)

**Round Robin**:
A pairing format in which every Attendee meets every other once over a fixed schedule — or, where the Event opposes Allegiances, every Attendee of the other Allegiance, the larger side taking Byes. An opponent left without a Game by a Drop gets a Bye. An Event may set fewer Rounds than the schedule holds, stopping part way, or more, in which case the schedule starts again from its beginning and the same pairs meet again. The whole schedule follows from the field as it stands when the first Round goes Live, so from then on nobody can enter, Organisers included; until then, pairing the first Round again takes in late entries.
_Avoid_: League, all-play-all

**Knockout**:
A pairing format in which the loser of each Game is out of the Event and the winners meet in the next Round, until one Attendee remains. The whole Event is Knockout from its first Round; how many Rounds it runs follows from the size of the field, not from the Organiser. A Game is won by the Attendee ahead on the first ranked Score Type that separates them, taken in the same order Standings are ranked in; where every ranked Score Type is level, an Organiser names the Attendee who advances, and the Result itself still stands as a draw. Where the field is not a power of two, every Bye falls in the first Round — just enough of them that the second Round is — so nobody has more than one and none come late. A Knockout Event never opposes Allegiances, since nothing could keep its later Games opposed. The field is fixed when the first Round goes Live, after which nobody can enter, Organisers included; until then, pairing the first Round again takes in late entries. The bracket is fixed by the first Round: the winners of neighbouring Games meet next, so every path to the final is known from the start, and only the first Round's Games can be swapped. An Attendee whose due opponent has Dropped gets a Bye. A Drop can be reversed only until the next Round goes Live: after that, the slot has gone to someone else. Likewise a Correction, or a change to the Organiser's choice on a level Game, cannot change who advanced once the next Round is Live; while it is Draft, the next Round is paired again to follow.
_Avoid_: Bracket (for the format), single elimination, top cut (a Knockout stage after other Rounds, which this is not)

**Eliminated**:
Out of a Knockout Event, either by losing a Game or by a Drop, as of a particular Round: the Round of the lost Game, or the Round a Dropped Attendee would next have played. An Eliminated Attendee is never paired again.
_Avoid_: Knocked out, out, lost (a Game can be lost without anyone being Eliminated outside Knockout)

**Random**:
A pairing format in which each Round is paired by chance, without regard to Standings. Its Organisers choose whether Rematches are avoided, and they are unless turned off; the choice can change at any time and governs only Rounds paired from then on. Standings are ranked as in any other format.
_Avoid_: Casual, shuffle

**Rematch**:
A Game between Attendees who have already met in an earlier Round of the same Event. Avoided wherever any other pairing exists, except where a Random Event's Organisers allow them or a Round Robin plays past its schedule.
_Avoid_: Repeat pairing

**Allegiance**:
The side an Attendee fights for in Events whose setting divides the field in two (for Horus Heresy, Loyalist or Traitor). Where an Event opposes allegiances, every Game must be between opposed Attendees, and this outranks keeping Attendees on equal scores together.
_Avoid_: Side, alignment, army

**Score Type**:
A named, per-Event dimension a Game is scored on (e.g. Victory Points, Match Points). An Event defines its own set. A Score Type is either submitted by Players or derived by the system from other scores, never both. Which Score Types are submitted is fixed once any Game in the Event has a Result. It carries an abbreviation — the heading it is shown under wherever a column of numbers has no room for the name (MP, VP) — which the platform works out from the name where the Organiser writes none.
_Avoid_: Metric, category, stat

**Match Points**:
The derived Score Type expressing the outcome of a Game — win, draw, or loss — as a number, so Standings can rank on results before margins. Computed by the system from Victory Points; a bye counts as a win.
_Avoid_: W/L/D, record, points (unqualified)

**Standing**:
An Attendee's ranked position in an Event, with its accumulated total per Score Type. Ranked on Match Points first, with other Score Types as tiebreakers; Attendees on equal scores share a position. A Knockout Event ranks instead on how far each Attendee got: the last one standing first, then by the Round they were Eliminated in, latest first, with those Eliminated in the same Round sharing a position. Their totals are still shown but rank nothing.
_Avoid_: Leaderboard entry, ranking, placing

**Invite**:
A time-limited credential emailed to one person for one Event, granting access as an unclaimed account. Issued either by the organiser to a Captain, or by a Captain to their partner. Expires shortly after the Event ends, by design, to push the recipient into claiming a real account. It is also the right to enter an Invite-only Event, and stays so once it has expired or been claimed: what it stops being is a way to log in.
_Avoid_: Magic link (that means permanent passwordless login, which this deliberately is not), invitation email

**Registration Mode**:
Whether an Event is Open — anyone may enter it — or Invite only — only someone holding an Invite to it may. It governs who may enter from then on, never who is already in: switching it leaves every Attendee where they are. Organisers may always enter people, whatever the mode.
_Avoid_: Privacy, access, visibility (an Invite-only Event is as visible as an Open one)

**Captain**:
The Player who registers an Attendee and invites its other members.
_Avoid_: Owner, team leader, primary player

**Claim**:
The act of an invited Player turning their unclaimed account into a real one by setting a password. Until a Player claims, they exist only as an invited account and stay out of public surfaces. Once claimed, their name and address are theirs alone; their Faction belongs to their place in the Event, so an Organiser can still correct it.
_Avoid_: Activate, verify, sign up

**Poll**:
A named vote run within an Event, with its own open window, its own limit on how many Attendees a Player may pick, and its own rule for who is eligible to be picked (best-painted army, favourite opponent, and so on).
_Avoid_: Award, competition, survey

**Ballot**:
The complete set of Attendees one Player has picked in one Poll. A Player replaces their whole Ballot rather than casting votes one at a time, and cannot pick the same Attendee twice.
_Avoid_: Vote (a Ballot may hold several), selection

**Banner**:
The single wide image an Organiser sets to give an Event its own face, shown behind the heading at the top of every Event screen. Not a Photo — it is not in the Gallery, is not attributed to a Player, and cannot be reacted to.
_Avoid_: Header image, cover, hero, photo

**Event Colour**:
The single accent colour an Organiser gives an Event, carried by that Event's screens in place of the platform's own. It never replaces colours that carry meaning — Allegiance, success, warning, failure — so an Event's look cannot be mistaken for a state. An Event without one wears the platform colour.
_Avoid_: Theme, theme colours, brand colour, palette

**Faction**:
The army or force a Player brings, drawn from the Event's Game System. A Player chooses their Faction before submitting their army list, and once the list is submitted their Faction is fixed with it: opponents prepare against both, so from then on only an Organiser can change it.
_Avoid_: Army, race, allegiance
