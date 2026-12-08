import type { ApiClient } from './client';
import { ApiError } from './errors';
import type { ScoreColumn, ScoredAttendee } from './rounds';

export interface GameMember {
    id: number;
    name: string;
    faction: { id: number; name: string } | null;
    /** Whether a list is in, which is said to every reader. */
    army_list_locked: boolean;
    /**
     * What the list says, and only for a reader entitled to it: the API omits
     * the key rather than nulling it when a team's lists are still closed, so
     * an absent key and an empty list mean different things — one is not yet
     * this reader's business, the other is what the Player submitted.
     */
    army_list?: string | null;
}

export interface GameAttendee extends ScoredAttendee {
    members: GameMember[];
}

/** What an open flag says, as an Organiser deciding it reads it. */
export interface OpenFlag {
    reason: string | null;
    flagged_by: { id: number; name: string };
    flagged_at: string | null;
}

export interface Game {
    id: number;
    table_number: number | null;
    is_bye: boolean;
    /** `status` says whether the Round is Live, which a Result waits for. */
    round: { id: number; number: number; name: string | null; status: 'draft' | 'live' };
    /** The columns this Game is scored on, sent whether or not it is played. */
    score_types: ScoreColumn[];
    result: {
        submitted_at: string | null;
        submitted_by?: { id: number; name: string } | null;
        edited_at: string | null;
        /** Who corrected it, since a correction is somebody else's change. */
        edited_by?: { id: number; name: string } | null;
        is_flagged: boolean;
        /**
         * The open flag, sent to an Organiser only: the API leaves the key out
         * for everyone else, who are told only that there is one.
         */
        flag?: OpenFlag | null;
    };
    /** Who goes through from a Knockout Game; null in any other format. */
    advancing?: GameAdvancing | null;
    attendees: GameAttendee[];
}

/**
 * Who goes through from a Knockout Game. `needs_choice` marks a played Game
 * level on every ranked Score Type: an Organiser names `attendee_id`, which
 * stays null until they do, and the Result still stands as a draw.
 * `is_choice_open` says the choice can still be made or changed, which stops
 * once the next Round is paired.
 */
export interface GameAdvancing {
    attendee_id: number | null;
    needs_choice: boolean;
    is_choice_open: boolean;
}

/**
 * Whether the API would take this Game's first Result now: none is in, its
 * Round is Live, and the Event is under way. An Organiser can read a Game
 * before all three hold, and a form offered then could only fail.
 */
export function acceptsFirstResult(game: Pick<Game, 'result' | 'round'>, eventStatus: string | undefined): boolean {
    return game.result.submitted_at === null
        && game.round.status === 'live'
        && (eventStatus === 'active' || eventStatus === 'completed');
}

/** One Game in full: its scoreline, and the lists behind it. */
export function fetchGame(client: ApiClient, slug: string, gameId: number): Promise<Game> {
    return client.get<{ data: Game }>(`/api/events/${encodeURIComponent(slug)}/games/${gameId}`)
        .then((response) => response.data);
}

export type SubmissionOutcome =
    /** The submission landed on this attempt. */
    | { status: 'submitted'; game: Game }
    /** It had already landed — this reader's own, recognised from the conflict body. */
    | { status: 'already_submitted'; game: Game }
    /** Someone else got there first with a different result. */
    | { status: 'conflict'; game: Game; message: string };

export type Scores = Record<number, Record<string, number>>;

interface ConflictBody {
    message?: string;
    data?: Game;
}

/**
 * Whether the stored result is the one this reader just sent.
 *
 * Compared by submitter and by the scores themselves: a Player whose response
 * was lost sends the identical request again, so if both agree, their
 * submission is the one that stands and telling them to dispute it would be
 * both wrong and alarming.
 */
export function isOwnSubmission(game: Game, submitterId: number, sent: Scores): boolean {
    if (game.result.submitted_by?.id !== submitterId) {
        return false;
    }

    return Object.entries(sent).every(([attendeeId, scores]) => {
        const stored = game.attendees.find((attendee) => attendee.id === Number(attendeeId));

        if (stored === undefined) {
            return false;
        }

        return Object.entries(scores).every(([slug, value]) => Number(stored.scores[slug]) === Number(value));
    });
}

/**
 * Submit a Game result, surviving the venue wifi it will actually be used on.
 *
 * A request that gets no answer is retried once, because it may never have
 * reached the API. If it did reach it, the retry comes back 409 — and the
 * conflict body carries the stored Game, so the reader is told their result
 * is in rather than told to dispute themselves.
 */
export async function submitResult(
    client: ApiClient,
    eventSlug: string,
    gameId: number,
    scores: Scores,
    submitterId: number,
): Promise<SubmissionOutcome> {
    const path = `/api/events/${eventSlug}/games/${gameId}/result`;
    const body = { scores: scoresForRequest(scores) };

    try {
        return { status: 'submitted', game: await sendOnce(client, path, body) };
    } catch (error) {
        if (error instanceof ApiError && error.kind === 'network') {
            return reconcile(client, path, body, scores, submitterId);
        }

        throw error;
    }
}

/**
 * The Game as it stands, carried by a 409 from a submission that lost the
 * race, or null for any other failure.
 */
export function conflictingGame(error: unknown): Game | null {
    if (!(error instanceof ApiError) || error.kind !== 'conflict') {
        return null;
    }

    return (error.body as ConflictBody | null)?.data ?? null;
}

async function reconcile(
    client: ApiClient,
    path: string,
    body: unknown,
    scores: Scores,
    submitterId: number,
): Promise<SubmissionOutcome> {
    try {
        return { status: 'submitted', game: await sendOnce(client, path, body) };
    } catch (error) {
        const game = conflictingGame(error);

        if (game === null || !(error instanceof ApiError)) {
            throw error;
        }

        return isOwnSubmission(game, submitterId, scores)
            ? { status: 'already_submitted', game }
            : { status: 'conflict', game, message: error.message };
    }
}

/**
 * Correct a Result an Organiser is responsible for.
 *
 * Only a Game that already has a Result can be corrected: a first entry,
 * a Bye's included, is a submission whoever makes it, and the API refuses a
 * correction with nothing to correct. The change is recorded against the
 * Organiser's name.
 *
 * On a Knockout Game, `advancingIfLevel` says who goes through should the
 * corrected Result be level; the API ignores it where the Result decides.
 */
export function correctGameResult(
    client: ApiClient,
    eventSlug: string,
    gameId: number,
    scores: Scores,
    advancingIfLevel: number | null = null,
): Promise<Game> {
    const body = advancingIfLevel === null
        ? { scores: scoresForRequest(scores) }
        : { scores: scoresForRequest(scores), advancing_attendee_id: advancingIfLevel };

    return client.put<{ data: Game }>(`/api/events/${eventSlug}/games/${gameId}/result`, body)
        .then((response) => response.data);
}

/**
 * Name who goes through from a level Knockout Game. Any Organiser may, until
 * the next Round is paired; the API refuses it on any Game its Result decides.
 */
export function nameAdvancing(client: ApiClient, eventSlug: string, gameId: number, attendeeId: number): Promise<Game> {
    return client.put<{ data: Game }>(`/api/events/${encodeURIComponent(eventSlug)}/games/${gameId}/advancing`, { attendee_id: attendeeId })
        .then((response) => response.data);
}

async function sendOnce(client: ApiClient, path: string, body: unknown): Promise<Game> {
    const response = await client.post<{ data: Game }>(path, body);

    return response.data;
}

/**
 * The API keys scores by Attendee id and Score Type slug.
 */
function scoresForRequest(scores: Scores): Record<string, Record<string, number>> {
    return Object.fromEntries(Object.entries(scores).map(([attendeeId, values]) => [String(attendeeId), values]));
}
