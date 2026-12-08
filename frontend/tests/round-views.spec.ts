import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { Router } from 'vue-router';

import { createApiClient } from '@/api';
import { keys } from '@/api/keys';
import { InMemoryTokenStorage } from '@/api/token-storage';
import { useEventPulse } from '@/composables/useEventPulse';
import { useSessionStore } from '@/stores/session';
import { createAppRouter } from '@/router';
import MyGameView from '@/views/MyGameView.vue';
import RoundsView from '@/views/RoundsView.vue';
import RoundView from '@/views/RoundView.vue';

const EVENT_SLUG = 'london-grand-tournament';

function eventBody(status = 'active') {
    return {
        data: {
            id: 1,
            name: 'London Grand Tournament',
            slug: EVENT_SLUG,
            description: null,
            status,
            starts_at: '2026-09-12T09:00:00Z',
            ends_at: '2026-09-13T18:00:00Z',
            max_attendees: null,
            attendee_size: 2,
            requires_allegiance: true,
            registration_closes_at: null,
            is_full: false,
            game_system: null,
            venue: { name: null, address: null, city: null, country: null },
            documents: [],
            viewer: null,
        },
    };
}

/** The Event as one of its Organisers reads it. */
function organiserEvent(status = 'active') {
    const body = eventBody(status);

    return {
        data: {
            ...body.data,
            viewer: {
                is_organiser: true,
                is_lead_organiser: true,
                is_attendee: false,
                attendee_id: null,
                permissions: { organise: true, register: false, manage_organisers: true },
            },
        },
    };
}

const ROUNDS = {
    data: [
        { id: 3, number: 1, name: 'Round 1', status: 'live', is_current: false },
        { id: 4, number: 2, name: null, status: 'live', is_current: true },
    ],
};

const ROUND = {
    data: {
        id: 4,
        number: 2,
        name: null,
        status: 'live',
        score_types: [
            { slug: 'match-points', name: 'Match Points', is_primary: false },
            { slug: 'victory-points', name: 'Victory Points', is_primary: true },
        ],
        games: [
            {
                id: 21,
                table_number: null,
                is_bye: true,
                result: { submitted_at: null, is_flagged: false },
                attendees: [{ id: 11, name: 'Odd One Out', is_winner: true, members: [], scores: {} }],
            },
            {
                id: 19,
                table_number: 5,
                is_bye: false,
                result: { submitted_at: null, is_flagged: false },
                attendees: [
                    { id: 9, name: 'Sons of Terra', is_winner: false, members: [], scores: {} },
                    { id: 10, name: 'The Warmaster\'s Own', is_winner: false, members: [], scores: {} },
                ],
            },
            {
                id: 18,
                table_number: 1,
                is_bye: false,
                result: { submitted_at: '2026-09-12T14:05:00Z', is_flagged: false },
                attendees: [
                    { id: 12, name: 'First Table', is_winner: true, members: [], scores: { 'match-points': '3.00', 'victory-points': '85.50' } },
                    { id: 13, name: 'Also First Table', is_winner: false, members: [], scores: { 'match-points': '0.00', 'victory-points': '70.00' } },
                ],
            },
        ],
    },
};

const PULSE = {
    data: {
        current_round: { id: 4, number: 2 },
        rounds: '2026-09-12T13:30:00Z',
        standings: null,
        polls: null,
    },
};

const NOT_FOUND = { status: 404, body: { message: 'Not Found.' } };

/** What a Game is scored on, where the test is about something else. */
const VICTORY_POINTS_ONLY = [
    { slug: 'victory-points', name: 'Victory Points', abbreviation: 'VP', is_primary: true, is_derived: false },
];

function stubApi(routes: Record<string, { status: number; body?: unknown }>) {
    const fetch = vi.fn((url: string, init?: RequestInit) => {
        void init;

        const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
        const match = Object.entries(routes).find(([pattern]) => path.endsWith(pattern));
        const { status, body } = match?.[1] ?? NOT_FOUND;

        return Promise.resolve({
            ok: status >= 200 && status < 300,
            status,
            headers: new Headers(),
            json: () => Promise.resolve(body ?? null),
        });
    });

    vi.stubGlobal('fetch', fetch);

    return fetch;
}

let router: Router;
let pinia: ReturnType<typeof createPinia>;
let queryClient: QueryClient;

function plugins(): never[] {
    return [pinia, router, [VueQueryPlugin, { queryClient }]] as never[];
}

function mountView(component: unknown, props: Record<string, unknown> = { eventSlug: EVENT_SLUG }) {
    return mount(component as never, ({ props, global: { plugins: plugins() } }) as never);
}

beforeEach(async () => {
    window.localStorage.clear();
    pinia = createPinia();
    setActivePinia(pinia);

    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    router = createAppRouter();
    createApiClient(router, { baseUrl: 'https://api.test', storage: new InMemoryTokenStorage() });

    await router.push(`/events/${EVENT_SLUG}/rounds`);
    await router.isReady();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the rounds tab', () => {
    it('takes a reader straight to the last published round', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        mountView(RoundsView);
        await flushPromises();

        expect(router.currentRoute.value.name).toBe('round');
        expect(router.currentRoute.value.params.roundId).toBe('4');
    });

    it('takes a reader to the round being played when every round is already published', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: {
                status: 200,
                body: { data: [
                    { id: 3, number: 1, name: null, status: 'live', is_current: false },
                    { id: 4, number: 2, name: null, status: 'live', is_current: true },
                    { id: 5, number: 3, name: null, status: 'live', is_current: false },
                ] },
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        mountView(RoundsView);
        await flushPromises();

        expect(router.currentRoute.value.params.roundId).toBe('4');
    });

    it('leaves nothing to go back to, having replaced itself', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const replace = vi.spyOn(router, 'replace');

        mountView(RoundsView);
        await flushPromises();

        expect(replace).toHaveBeenCalledTimes(1);
    });

    it('walks past a draft, which is not the round being played', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: {
                status: 200,
                body: { data: [...ROUNDS.data, { id: 5, number: 3, name: null, status: 'draft', is_current: false }] },
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        mountView(RoundsView);
        await flushPromises();

        expect(router.currentRoute.value.params.roundId).toBe('4');
    });

    it('lands an organiser on their draft when it is the only round there is', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: {
                status: 200,
                body: { data: [{ id: 5, number: 1, name: null, status: 'draft', is_current: false }] },
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        mountView(RoundsView);
        await flushPromises();

        expect(router.currentRoute.value.params.roundId).toBe('5');
    });

    it('says pairings will appear rather than showing an empty page', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundsView);
        await flushPromises();

        expect(view.get('[data-testid="rounds-empty"]').text()).toContain('published');
        expect(router.currentRoute.value.name).toBe('rounds');
    });
});

describe('the round detail', () => {
    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('carries no back link, because the rounds chip is pinned a tap away', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="back-to-rounds"]').exists()).toBe(false);
    });

    it('shows every pairing with its table number, tables first and in order', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const tables = view.findAll('[data-testid="pairing-table"]').map((node) => node.text());
        // Table 1, then table 5, then the Bye — which has no table to cross to.
        expect(tables).toEqual(['Table 1', 'Table 5', 'Bye']);

        expect(view.get('[data-testid="pairing-19"]').text()).toContain('Sons of Terra');
        // The header already says Bye, so the card does not say it twice.
        expect(view.get('[data-testid="pairing-21"]').find('[data-testid="pairing-bye"]').exists()).toBe(false);
    });

    it('lists every bye after the tables when a round holds more than one', async () => {
        const twoByes = {
            data: {
                ...ROUND.data,
                games: [
                    ...ROUND.data.games,
                    {
                        id: 22,
                        table_number: null,
                        is_bye: true,
                        result: { submitted_at: null, is_flagged: false },
                        attendees: [{ id: 14, name: 'Left Standing', is_winner: true, members: [], scores: {} }],
                    },
                ],
            },
        };

        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: twoByes },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const tables = view.findAll('[data-testid="pairing-table"]').map((node) => node.text());
        expect(tables).toEqual(['Table 1', 'Table 5', 'Bye', 'Bye']);

        expect(view.get('[data-testid="pairing-21"]').text()).toContain('Odd One Out');
        expect(view.get('[data-testid="pairing-22"]').text()).toContain('Left Standing');
    });

    it('says nothing about a rematch to a reader the API did not tell', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairing-rematch"]').exists()).toBe(false);
    });

    it('marks a rematch beside the table for the organiser who was told', async () => {
        const round = { data: { ...ROUND.data, games: ROUND.data.games.map((game) => ({ ...game, is_rematch: game.id === 19 })) } };

        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: round },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const badge = view.get('[data-testid="pairing-19"] [data-testid="pairing-rematch"]');

        // An icon, with the name it cannot carry itself kept for a screen reader.
        expect(badge.find('svg').exists()).toBe(true);
        expect(badge.get('.sr-only').text()).toBe('Rematch');

        // Beside the table number, not opposite it: same group, and the group
        // is the one the table leads.
        const leading = view.get('[data-testid="pairing-19"] header > span:first-child');

        expect(leading.find('[data-testid="pairing-table"]').exists()).toBe(true);
        expect(leading.find('[data-testid="pairing-rematch"]').exists()).toBe(true);

        expect(view.get('[data-testid="pairing-18"]').find('[data-testid="pairing-rematch"]').exists()).toBe(false);
    });

    it('lists the primary score alone, and names it for a screen reader', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const headings = view.get('[data-testid="pairing-18"] [data-testid="pairing-columns"]');

        // Victory points are played for at the table; match points fall out
        // of the result, so the list carries the one and not the other.
        expect(headings.get('[data-testid="column-victory-points"]').text()).toContain('Victory Points');
        expect(headings.find('[data-testid="column-match-points"]').exists()).toBe(false);

        // Once per card, not once per team.
        expect(view.get('[data-testid="pairing-18"]').findAll('[data-testid="pairing-columns"]')).toHaveLength(1);

        // Read out, not drawn: the same column repeats down every game in the
        // round, so its initials are noise on the list and only the number is
        // shown. A screen reader still hears what it is.
        expect(headings.classes()).toContain('sr-only');
    });

    it('sets the table and the result as labels, and pins the score to one edge', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        // Both facts a reader picks a game out by wear the same pill — the
        // one the game screen wears too, so tapping a row lands on the thing
        // that was tapped rather than on a restatement of it.
        for (const testid of ['pairing-table', 'pairing-finished']) {
            expect(view.get(`[data-testid="pairing-18"] [data-testid="${testid}"]`).classes())
                .toContain('game-label');
        }

        // A fixed column on the right, so a run of games reads as two straight
        // edges and the names take everything that is left.
        expect(view.get('[data-testid="pairing-18"] [data-testid="score-12-victory-points"]').classes())
            .toEqual(expect.arrayContaining(['w-16', 'text-end']));

        // A rule between the games, so it is clear where one game's two teams
        // end and the next one's begin. Divided, not boxed.
        expect(view.get('[data-testid="pairings"]').classes())
            .toEqual(expect.arrayContaining(['divide-y', 'divide-card-divider']));
    });

    it('marks the winning team, and leaves a game nobody won unmarked', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const won = view.get('[data-testid="pairing-team-12"]');
        const lost = view.get('[data-testid="pairing-team-13"]');

        // Weighted and ticked, with the tick named for a screen reader.
        expect(won.get('th').classes()).toContain('font-semibold');
        expect(won.get('[data-testid="winner-12"]').find('svg').exists()).toBe(true);
        expect(won.get('[data-testid="winner-12"] .sr-only').text()).toBe('Won');

        expect(lost.get('th').classes()).toContain('font-normal');
        expect(lost.find('[data-testid="winner-13"]').exists()).toBe(false);

        // Still being played, so neither side is ahead of the other yet.
        expect(view.find('[data-testid="winner-9"]').exists()).toBe(false);
        expect(view.find('[data-testid="winner-10"]').exists()).toBe(false);
    });

    it('says a game is finished once its result is in', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="pairing-18"]').find('[data-testid="pairing-finished"]').exists()).toBe(true);
        // Still being played, so it says what it is instead.
        expect(view.get('[data-testid="pairing-19"]').find('[data-testid="pairing-finished"]').exists()).toBe(false);
    });

    it('lines both teams up on the same score columns, in the same order', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const played = view.get('[data-testid="pairing-18"]');

        expect(played.get('[data-testid="pairing-team-12"]').text()).toContain('First Table');
        // The column holds two decimal places so half points survive; a card
        // read at a glance shows 85.5 rather than 85.50.
        expect(played.get('[data-testid="pairing-team-12"]').findAll('[data-testid^="score-"]').map((n) => n.text()))
            .toEqual(['85.5']);
        expect(played.get('[data-testid="pairing-team-13"]').findAll('[data-testid^="score-"]').map((n) => n.text()))
            .toEqual(['70']);

        // A Game nobody has played yet shows the column it is waiting on with
        // a dash under it: a blank reads as a number that failed to load, and
        // a zero reads as a nil-all somebody actually played.
        expect(view.get('[data-testid="pairing-team-9"]').findAll('[data-testid^="score-"]').map((n) => n.text()))
            .toEqual(['—']);
    });

    it('moves between rounds on the chevrons either side of the name', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="round-name"]').text()).toBe('Round 2');
        expect(view.get('[data-testid="previous-round"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/rounds/3`);
        expect(view.get('[data-testid="previous-round"]').classes()).toContain('text-primary');
    });

    it('greys the chevron at the end of the rounds rather than dropping it', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        // Round 2 is the last one there is, so there is nowhere forward to go —
        // but the arrow stays put, or the name shifts sideways at the ends.
        const forward = view.get('[data-testid="next-round"]');

        expect(forward.attributes('href')).toBeUndefined();
        expect(forward.classes()).toContain('text-muted-foreground');
        expect(forward.attributes('aria-hidden')).toBe('true');
    });

    it('names the round a chevron leads to, so it is not just an arrow', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="previous-round"]').attributes('aria-label')).toBe('Go to Round 1');
    });

    it('filters the games down to a team the reader is looking for', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="game-search"]').setValue('sons of');

        // Matched on either team of the game, and case does not matter.
        expect(view.findAll('[data-testid^="pairing-1"]').map((row) => row.attributes('data-testid')))
            .toEqual(['pairing-19']);
        expect(view.find('[data-testid="pairing-18"]').exists()).toBe(false);
        expect(view.find('[data-testid="pairing-21"]').exists()).toBe(false);
    });

    it('spends no line on a label, and searches from the placeholder alone', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const field = view.get('[data-testid="game-search"]');

        expect(field.attributes('type')).toBe('search');
        expect(field.attributes('placeholder')).toContain('team name');

        // Off the screen, still in the markup: an input with no accessible
        // name says nothing to a screen reader.
        const label = view.get(`label[for="${field.attributes('id')}"]`);

        expect(label.classes()).toContain('sr-only');
        expect(label.text()).toBe('Search by team name');
    });

    it('says nothing matched rather than reading as a round with no games', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: ROUND },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="game-search"]').setValue('nobody here');

        expect(view.get('[data-testid="pairings-unmatched"]').text()).toContain('nobody here');
        expect(view.find('[data-testid="pairings-empty"]').exists()).toBe(false);
    });

    it('answers a draft round the same way as one that does not exist', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '9' });
        await flushPromises();

        const notice = view.get('[data-testid="missing"]').text().toLowerCase();
        expect(notice).toContain('not found');
        expect(notice).not.toContain('draft');
        expect(notice).not.toContain('permission');
    });
});

describe('the pulse', () => {
    /** A bare host, so the composable is exercised without a screen around it. */
    function hostFor(inProgress: boolean) {
        return defineComponent({
            setup() {
                const pulse = useEventPulse(EVENT_SLUG, inProgress);

                return () => h('span', { 'data-testid': 'polling' }, String(pulse.isPolling.value));
            },
        });
    }

    it('retires the rounds when a round is published, and nothing else', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE } });

        // Both resources are already cached and fresh.
        queryClient.setQueryData(keys.rounds(EVENT_SLUG), ROUNDS.data);
        queryClient.setQueryData(keys.standings(EVENT_SLUG), []);

        mount(hostFor(true), { global: { plugins: plugins() } } as never);
        await flushPromises();

        stubApi({
            [`/api/events/${EVENT_SLUG}/pulse`]: {
                status: 200,
                body: { data: { ...PULSE.data, current_round: { id: 5, number: 3 }, rounds: '2026-09-12T15:00:00Z' } },
            },
        });

        await queryClient.refetchQueries({ queryKey: keys.pulse(EVENT_SLUG) });
        await flushPromises();

        expect(queryClient.getQueryState(keys.rounds(EVENT_SLUG))?.isInvalidated).toBe(true);
        // A published Round says nothing about the Standings.
        expect(queryClient.getQueryState(keys.standings(EVENT_SLUG))?.isInvalidated).toBe(false);
    });

    it('does not poll an event that is not being run', async () => {
        const fetch = stubApi({ [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE } });

        const view = mount(hostFor(false), { global: { plugins: plugins() } } as never);
        await flushPromises();

        expect(view.get('[data-testid="polling"]').text()).toBe('false');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('polls an event that is being run', async () => {
        const fetch = stubApi({ [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE } });

        const view = mount(hostFor(true), { global: { plugins: plugins() } } as never);
        await flushPromises();

        expect(view.get('[data-testid="polling"]').text()).toBe('true');
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});

describe('a Player with the bye', () => {
    it('is told it counts as a win, and is offered nothing to submit', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: {
                status: 200,
                body: {
                    data: {
                        id: 21,
                        table_number: null,
                        is_bye: true,
                        round: { id: 4, number: 2, name: 'Round 2' },
                        score_types: VICTORY_POINTS_ONLY,
                        result: { submitted_at: null, edited_at: null, is_flagged: false },
                        attendees: [{ id: 9, name: 'Odd One Out', members: [], scores: {} }],
                    },
                },
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mount(MyGameView as never, ({
            props: { eventSlug: EVENT_SLUG },
            global: { plugins: plugins() },
        }) as never);
        await flushPromises();

        expect(view.get('[data-testid="bye-notice"]').text()).toContain('win');

        // The API refuses a result for a Bye, so offering the form would be
        // inviting the Player to fail.
        expect(view.find('[data-testid="submit-result"]').exists()).toBe(false);
        expect(view.find('[data-testid="my-score"]').exists()).toBe(false);
        expect(view.find('[data-testid="opponent"]').exists()).toBe(false);

        // No table to cross the hall to.
        expect(view.get('[data-testid="table-number"]').text()).toBe('—');
    });
});

describe('a Player looking up what they will face', () => {
    it('links from their game to the opposing team, where revealed lists live', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: {
                status: 200,
                body: {
                    data: {
                        id: 18,
                        table_number: 5,
                        is_bye: false,
                        round: { id: 4, number: 2, name: 'Round 2' },
                        score_types: VICTORY_POINTS_ONLY,
                        result: { submitted_at: null, edited_at: null, is_flagged: false },
                        attendees: [
                            { id: 9, name: 'Mine', members: [], scores: {} },
                            { id: 10, name: 'Theirs', members: [], scores: {} },
                        ],
                    },
                },
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(MyGameView);
        await flushPromises();

        expect(view.get('[data-testid="opponent-link"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/attendees/10`);
    });
});

describe('an organiser playing before the event is under way', () => {
    it('sees their game, but is told results open later rather than offered a form the API refuses', async () => {
        const game = {
            data: {
                id: 18,
                table_number: 5,
                is_bye: false,
                round: { id: 4, number: 1, name: 'Round 1' },
                score_types: VICTORY_POINTS_ONLY,
                result: { submitted_at: null, edited_at: null, is_flagged: false },
                attendees: [
                    { id: 9, name: 'Mine', members: [], scores: {} },
                    { id: 10, name: 'Theirs', members: [], scores: {} },
                ],
            },
        };

        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: game },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody('published') },
        });

        const early = mountView(MyGameView);
        await flushPromises();

        expect(early.get('[data-testid="opponent"]').text()).toBe('Theirs');
        expect(early.find('[data-testid="submit-result"]').exists()).toBe(false);
        expect(early.get('[data-testid="results-not-open"]').text()).toContain('once the event is under way');

        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: game },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody('active') },
        });

        queryClient.clear();
        const underWay = mountView(MyGameView);
        await flushPromises();

        expect(underWay.find('[data-testid="submit-result"]').exists()).toBe(true);
        expect(underWay.find('[data-testid="results-not-open"]').exists()).toBe(false);
    });
});

describe('a Player whose event was cancelled', () => {
    it('is told results are no longer taken, and offered neither the form nor a flag', async () => {
        const game = (submittedAt: string | null) => ({
            data: {
                id: 18,
                table_number: 5,
                is_bye: false,
                round: { id: 4, number: 1, name: 'Round 1' },
                score_types: VICTORY_POINTS_ONLY,
                result: { submitted_at: submittedAt, edited_at: null, is_flagged: false },
                attendees: [
                    { id: 9, name: 'Mine', members: [], scores: {} },
                    { id: 10, name: 'Theirs', members: [], scores: {} },
                ],
            },
        });

        for (const submittedAt of [null, '2026-09-12T11:00:00Z']) {
            stubApi({
                [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: game(submittedAt) },
                [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody('cancelled') },
            });

            queryClient.clear();
            const view = mountView(MyGameView);
            await flushPromises();

            expect(view.find('[data-testid="submit-result"]').exists()).toBe(false);
            expect(view.find('[data-testid="flag-form"]').exists()).toBe(false);
            expect(view.get('[data-testid="results-not-open"]').text()).toContain('was cancelled');
        }
    });
});

describe('a Player entering their result', () => {
    const KILL_POINTS_GAME = {
        data: {
            id: 18,
            table_number: 5,
            is_bye: false,
            round: { id: 4, number: 2, name: 'Round 2' },
            score_types: [
                { slug: 'kill-points', name: 'Kill Points', abbreviation: 'KP', is_primary: true, is_derived: false },
                { slug: 'match-points', name: 'Match Points', abbreviation: 'MP', is_primary: false, is_derived: true },
                { slug: 'secondary-objectives', name: 'Secondary Objectives', abbreviation: 'SO', is_primary: false, is_derived: false },
            ],
            result: { submitted_at: null, edited_at: null, is_flagged: false },
            attendees: [
                { id: 9, name: 'Mine', members: [], scores: {} },
                { id: 10, name: 'Theirs', members: [], scores: {} },
            ],
        },
    };

    it('enters every column the Event is scored on, whatever it is called, and nothing worked out from them', async () => {
        useSessionStore().viewer = { id: 12, public_name: 'Ada Lovelace', email: 'ada@example.com', is_claimed: true, email_verified: true, unread_notifications_count: 0 };

        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: KILL_POINTS_GAME },
            [`/api/events/${EVENT_SLUG}/games/18/result`]: { status: 201, body: { data: { ...KILL_POINTS_GAME.data, result: { submitted_at: '2026-09-12T14:05:00Z', submitted_by: { id: 12, name: 'Ada Lovelace' }, edited_at: null, is_flagged: false } } } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(MyGameView);
        await flushPromises();

        expect(view.find('[data-testid="score-input-9-match-points"]').exists()).toBe(false);

        // Half a result is not one, so there is nothing to send until it is whole.
        await view.get('[data-testid="score-input-9-kill-points"]').setValue('12');
        await view.get('[data-testid="score-input-9-secondary-objectives"]').setValue('1');
        await view.get('[data-testid="score-input-10-kill-points"]').setValue('8');
        expect(view.get('[data-testid="submit-result"]').attributes('disabled')).toBeDefined();

        await view.get('[data-testid="score-input-10-secondary-objectives"]').setValue('5');
        await view.get('form').trigger('submit');
        await flushPromises();

        const submitted = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/games/18/result') && init?.method === 'POST')!;
        expect(JSON.parse(submitted[1]?.body as string)).toEqual({
            scores: {
                9: { 'kill-points': 12, 'secondary-objectives': 1 },
                10: { 'kill-points': 8, 'secondary-objectives': 5 },
            },
        });
    });
});

describe('a Player who disagrees with the result', () => {
    function submittedGame(overrides: Record<string, unknown> = {}) {
        return {
            data: {
                id: 18,
                table_number: 5,
                is_bye: false,
                round: { id: 4, number: 2, name: 'Round 2' },
                score_types: VICTORY_POINTS_ONLY,
                result: { submitted_at: '2026-09-12T14:05:00Z', edited_at: null, is_flagged: false, ...overrides },
                attendees: [
                    { id: 9, name: 'Mine', members: [], scores: { 'victory-points': 70 } },
                    { id: 10, name: 'Theirs', members: [], scores: { 'victory-points': 85 } },
                ],
            },
        };
    }

    it('flags it for an organiser, in their own words', async () => {
        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: submittedGame() },
            [`/api/events/${EVENT_SLUG}/games/18/flag`]: { status: 200, body: { data: {} } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(MyGameView);
        await flushPromises();

        await view.get('[data-testid="flag-reason"]').setValue('We agreed 85-70 the other way round.');
        await view.get('[data-testid="flag-result"]').trigger('click');
        await flushPromises();

        const flagged = fetch.mock.calls.find(([url]) => String(url).endsWith('/games/18/flag'))!;
        expect(flagged[1]?.method).toBe('POST');
        expect(JSON.parse(flagged[1]?.body as string)).toEqual({ reason: 'We agreed 85-70 the other way round.' });
    });

    it('is told an organiser has it, and is not asked to flag it twice', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: submittedGame({ is_flagged: true }) },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(MyGameView);
        await flushPromises();

        expect(view.get('[data-testid="result-flagged"]').text()).toContain('organiser');
        expect(view.find('[data-testid="flag-form"]').exists()).toBe(false);
    });

    it('sees who corrected the result, since the change was not theirs', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/my-game`]: {
                status: 200,
                body: submittedGame({
                    edited_at: '2026-09-12T15:00:00Z',
                    edited_by: { id: 4, name: 'Rogal Dorn' },
                }),
            },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(MyGameView);
        await flushPromises();

        expect(view.get('[data-testid="result-corrected"]').text()).toContain('Rogal Dorn');
    });
});

describe('an organiser reviewing a draft round', () => {
    const DRAFT_ROUNDS = {
        data: [
            { id: 3, number: 1, name: 'Round 1', status: 'live', is_current: true },
            { id: 4, number: 2, name: null, status: 'draft', is_current: false },
        ],
    };

    function draftRound(overrides: Record<string, unknown> = {}) {
        return {
            data: {
                ...ROUND.data,
                status: 'draft',
                games: ROUND.data.games.map((game) => ({ ...game, result: { submitted_at: null, is_flagged: false }, is_rematch: game.id === 19 })),
                ...overrides,
            },
        };
    }

    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('sees what the round holds before publishing it', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound() },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="draft-summary"]').text()).toBe('2 games · 1 bye · 1 rematch');
        expect(view.get('[data-testid="publish-round"]').text()).toBe('Publish Round 2');
    });

    it('publishes it after asking, and stays on the round now it is live', async () => {
        let published = false;
        const live = () => draftRound({ status: published ? 'live' : 'draft' });
        const fetch = vi.fn((url: string, init?: RequestInit) => {
            const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
            const method = (init?.method ?? 'GET').toUpperCase();

            if (method === 'POST' && path.endsWith('/rounds/4/publish')) {
                published = true;
            }

            const body = path.endsWith('/rounds/4') || path.endsWith('/rounds/4/publish')
                ? live()
                : path.endsWith('/rounds')
                    ? { data: DRAFT_ROUNDS.data.map((round) => ({ ...round, status: published ? 'live' : round.status })) }
                    : path.endsWith('/pulse') ? PULSE : organiserEvent();

            return Promise.resolve({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });
        });

        vi.stubGlobal('fetch', fetch);

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="publish-round"]').trigger('click');

        const dialog = view.get('[data-testid="publish-round-confirm"]');
        expect(dialog.get('h2').text()).toBe('Publish Round 2?');
        expect(dialog.text()).toContain('Players see their pairings and are told now.');

        const reads = (suffix: string) => fetch.mock.calls
            .filter(([url, init]) => String(url).split('?')[0]?.endsWith(suffix) && (init?.method ?? 'GET') === 'GET').length;
        const before = { rounds: reads('/rounds'), round: reads('/rounds/4'), event: reads(`/events/${EVENT_SLUG}`) };

        // An Organiser who also plays has a Game of their own in the Round.
        queryClient.setQueryData(keys.myGame(EVENT_SLUG), { data: null });

        await view.get('[data-testid="publish-round-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url, init]) => String(url).endsWith('/rounds/4/publish') && init?.method === 'POST')).toBe(true);
        expect(router.currentRoute.value.params.roundId).toBe('4');
        expect(view.find('[data-testid="draft-badge"]').exists()).toBe(false);
        expect(view.find('[data-testid="draft-actions"]').exists()).toBe(false);
        expect(reads('/rounds')).toBeGreaterThan(before.rounds);
        expect(reads(`/events/${EVENT_SLUG}`)).toBeGreaterThan(before.event);
        // The publish answered with the Round itself, so it is not read again.
        expect(reads('/rounds/4')).toBe(before.round);
        expect(queryClient.getQueryState(keys.myGame(EVENT_SLUG))?.isInvalidated).toBe(true);
    });

    describe('swapping opponents', () => {
        const SWAP = `/api/events/${EVENT_SLUG}/rounds/4/swap`;

        /** Tables 1 and 5 with their second teams exchanged. */
        const SWAPPED = draftRound({
            games: draftRound().data.games.map((game) => {
                if (game.id === 18) {
                    return { ...game, attendees: [game.attendees[0], { id: 10, name: 'The Warmaster\'s Own', is_winner: false, members: [], scores: {} }] };
                }

                if (game.id === 19) {
                    return { ...game, attendees: [game.attendees[0], { id: 13, name: 'Also First Table', is_winner: false, members: [], scores: {} }] };
                }

                return game;
            }),
        });

        const REPAIRED_ONE_GAME = draftRound({ games: [{ ...draftRound().data.games[2], id: 40 }] });

        function routes(swap: { status: number; body?: unknown }) {
            return {
                [SWAP]: swap,
                [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound() },
                [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
                [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
                [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
            };
        }

        function swapCalls(fetch: ReturnType<typeof vi.fn>) {
            return fetch.mock.calls.filter(([url, init]) => String(url).endsWith('/rounds/4/swap') && (init as RequestInit | undefined)?.method === 'POST');
        }

        async function swapMode() {
            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();
            await view.get('[data-testid="swap-opponents"]').trigger('click');

            return view;
        }

        it('swaps the two games picked, at once, and stays ready for another', async () => {
            const fetch = stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');

            expect(view.get('[data-testid="select-game-18"]').attributes('aria-pressed')).toBe('true');
            expect(view.get('[data-testid="swap-bar"]').text()).toContain('Pick a second game');
            expect(router.currentRoute.value.name).toBe('round');

            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            const [call] = swapCalls(fetch);
            expect(JSON.parse(String((call?.[1] as RequestInit).body))).toEqual({ game_ids: [18, 19] });
            expect(view.get('[data-testid="pairing-19"]').text()).toContain('Also First Table');
            expect(view.get('[data-testid="pairing-18"]').text()).toContain('The Warmaster\'s Own');

            // Still choosing, with nothing picked, so the next swap is two taps away.
            expect(view.find('[data-testid="select-game-18"]').exists()).toBe(true);
            expect(view.get('[data-testid="select-game-18"]').attributes('aria-pressed')).toBe('false');
        });

        it('chains a second swap without leaving the mode', async () => {
            const fetch = stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            await view.get('[data-testid="select-game-19"]').trigger('click');
            await view.get('[data-testid="select-game-18"]').trigger('click');
            await flushPromises();

            const bodies = swapCalls(fetch).map(([, init]) => JSON.parse(String((init as RequestInit).body)));
            expect(bodies).toEqual([{ game_ids: [18, 19] }, { game_ids: [19, 18] }]);
        });

        it('takes a bye as one of the two games', async () => {
            const fetch = stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            await view.get('[data-testid="select-game-21"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            expect(JSON.parse(String((swapCalls(fetch)[0]?.[1] as RequestInit).body))).toEqual({ game_ids: [21, 19] });
        });

        it('lets go of a pick on cancel, and of the mode on done', async () => {
            const fetch = stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="swap-cancel"]').trigger('click');

            expect(view.get('[data-testid="select-game-18"]').attributes('aria-pressed')).toBe('false');

            await view.get('[data-testid="swap-done"]').trigger('click');

            expect(view.find('[data-testid="swap-bar"]').exists()).toBe(false);
            expect(view.find('[data-testid="open-game-18"]').exists()).toBe(true);
            expect(swapCalls(fetch)).toHaveLength(0);
        });

        it('keeps the search working while picking', async () => {
            stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="game-search"]').setValue('warmaster');

            expect(view.findAll('[data-testid^="select-game-"]').map((node) => node.attributes('data-testid'))).toEqual(['select-game-19']);
            expect(view.get('[data-testid="swap-bar"]').text()).toContain('Pick a second game');
        });

        it('shows the refusal in the bar and clears the pick', async () => {
            const fetch = stubApi(routes({ status: 422, body: { message: 'Swapping these would pair two Loyalist teams.' } }));
            const reads = () => fetch.mock.calls
                .filter(([url, init]) => String(url).split('?')[0]?.endsWith('/rounds/4') && (init?.method ?? 'GET') === 'GET').length;
            const view = await swapMode();
            const before = reads();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            expect(view.get('[data-testid="swap-problem"]').text()).toBe('Swapping these would pair two Loyalist teams.');
            expect(view.get('[data-testid="select-game-18"]').attributes('aria-pressed')).toBe('false');
            expect(view.get('[data-testid="pairing-19"]').text()).toContain('The Warmaster\'s Own');
            expect(reads()).toBeGreaterThan(before);
        });

        /** A fetch whose swap answers only when told to; everything else answers at once. */
        function slowSwap(swapBody: unknown = SWAPPED, regenerateBody: unknown = null) {
            let answerSwap: (() => void) | null = null;
            let answerPublish: (() => void) | null = null;

            const fetch = vi.fn((url: string) => {
                const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
                const respond = (body: unknown) => ({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });

                if (path.endsWith('/rounds/4/swap')) {
                    return new Promise((resolve) => {
                        answerSwap = () => resolve(respond(swapBody));
                    });
                }

                if (path.endsWith('/rounds/4/publish')) {
                    return new Promise((resolve) => {
                        answerPublish = () => resolve(respond(draftRound({ status: 'live' })));
                    });
                }

                if (path.endsWith('/rounds/4/regenerate')) {
                    return Promise.resolve(respond(regenerateBody));
                }

                const body = path.endsWith('/rounds/3')
                    ? { data: { ...ROUND.data, id: 3, number: 1, name: 'Round 1' } }
                    : path.endsWith('/rounds/4')
                        ? draftRound()
                        : path.endsWith('/rounds') ? DRAFT_ROUNDS : path.endsWith('/pulse') ? PULSE : organiserEvent();

                return Promise.resolve(respond(body));
            });

            vi.stubGlobal('fetch', fetch);

            return { fetch, answerSwap: () => answerSwap!(), answerPublish: () => answerPublish!() };
        }

        it('writes a swap to the round it was made on, even after moving to another', async () => {
            const { answerSwap } = slowSwap();
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            await (view as unknown as { setProps: (props: Record<string, unknown>) => Promise<void> }).setProps({ eventSlug: EVENT_SLUG, roundId: '3' });
            await flushPromises();

            answerSwap();
            await flushPromises();

            const other = queryClient.getQueryData<{ id: number; status: string }>(keys.round(EVENT_SLUG, 3));
            expect(other?.id).toBe(3);
            expect(other?.status).toBe('live');
            expect(queryClient.getQueryData<{ games: { id: number; attendees: { name: string }[] }[] }>(keys.round(EVENT_SLUG, 4))
                ?.games.find((game) => game.id === 19)?.attendees.map((attendee) => attendee.name)).toContain('Also First Table');
        });

        it('holds publish and pair again while a swap is on its way', async () => {
            const { answerSwap } = slowSwap();
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            expect(view.get('[data-testid="publish-round"]').attributes('disabled')).toBeDefined();
            expect(view.get('[data-testid="pair-again"]').attributes('disabled')).toBeDefined();

            answerSwap();
            await flushPromises();

            expect(view.get('[data-testid="publish-round"]').attributes('disabled')).toBeUndefined();
        });

        it('holds the picking while the round is being published', async () => {
            const { fetch, answerPublish } = slowSwap();
            const view = await swapMode();

            await view.get('[data-testid="publish-round"]').trigger('click');
            await view.get('[data-testid="publish-round-confirm-confirm"]').trigger('click');
            await flushPromises();

            expect(view.get('[data-testid="select-game-18"]').attributes('disabled')).toBeDefined();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="select-game-19"]').trigger('click');
            await flushPromises();

            expect(swapCalls(fetch)).toHaveLength(0);

            answerPublish();
            await flushPromises();
        });

        it('lets go of a pick once the round is paired again, since its games are gone', async () => {
            slowSwap(SWAPPED, REPAIRED_ONE_GAME);
            const view = await swapMode();

            await view.get('[data-testid="select-game-18"]').trigger('click');
            await view.get('[data-testid="pair-again"]').trigger('click');
            await view.get('[data-testid="pair-again-confirm-confirm"]').trigger('click');
            await flushPromises();

            expect(view.get('[data-testid="swap-bar"]').text()).toContain('Pick two games to swap opponents');
        });

        it('fades the mark on a swapped game rather than snapping it off', async () => {
            stubApi(routes({ status: 200, body: SWAPPED }));
            const view = await swapMode();

            expect(view.get('[data-testid="select-game-18"]').classes()).toContain('transition-colors');
        });

        it('is not offered in a round robin, which follows its schedule', async () => {
            stubApi({
                ...routes({ status: 200, body: SWAPPED }),
                [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...organiserEvent().data, pairing_format: 'round_robin' } } },
            });

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            expect(view.find('[data-testid="publish-round"]').exists()).toBe(true);
            expect(view.find('[data-testid="swap-opponents"]').exists()).toBe(false);
        });
    });

    describe('pairing it again', () => {
        const REGENERATE = `/api/events/${EVENT_SLUG}/rounds/4/regenerate`;

        const REPAIRED = draftRound({
            games: [
                {
                    id: 30,
                    table_number: 1,
                    is_bye: false,
                    is_rematch: false,
                    result: { submitted_at: null, is_flagged: false },
                    attendees: [
                        { id: 9, name: 'Sons of Terra', is_winner: false, members: [], scores: {} },
                        { id: 12, name: 'First Table', is_winner: false, members: [], scores: {} },
                    ],
                },
            ],
        });

        function routes(regenerate: { status: number; body?: unknown }) {
            return {
                [REGENERATE]: regenerate,
                [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound() },
                [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
                [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
                [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
            };
        }

        it('replaces the pairing in place after asking, and says so', async () => {
            const fetch = stubApi(routes({ status: 200, body: REPAIRED }));

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            await view.get('[data-testid="pair-again"]').trigger('click');

            const dialog = view.get('[data-testid="pair-again-confirm"]');
            expect(dialog.get('h2').text()).toBe('Pair Round 2 again?');
            expect(dialog.text()).toContain('Any swaps you\'ve made will be lost.');

            await view.get('[data-testid="pair-again-confirm-confirm"]').trigger('click');
            await flushPromises();

            expect(fetch.mock.calls.some(([url, init]) => String(url).endsWith('/rounds/4/regenerate') && init?.method === 'POST')).toBe(true);
            expect(view.find('[data-testid="pairing-30"]').exists()).toBe(true);
            expect(view.find('[data-testid="pairing-19"]').exists()).toBe(false);
            expect(view.get('[data-testid="draft-summary"]').text()).toBe('1 game \u00b7 0 byes');
            expect(view.get('[data-testid="paired-again"]').text()).toBe('Paired again');
            expect(view.get('[data-testid="paired-again"]').attributes('role')).toBe('status');
        });

        it('keeps the new pairing when a read of the old one was already on its way', async () => {
            let releaseStaleRead: (() => void) | null = null;
            let reads = 0;

            const fetch = vi.fn((url: string, init?: RequestInit) => {
                const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
                const respond = (body: unknown) => ({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });

                if (path.endsWith('/rounds/4/regenerate') && init?.method === 'POST') {
                    return Promise.resolve(respond(REPAIRED));
                }

                if (path.endsWith('/rounds/4')) {
                    reads += 1;

                    // The second read is the pulse's, and it is slow.
                    return reads === 1
                        ? Promise.resolve(respond(draftRound()))
                        : new Promise((resolve) => {
                            releaseStaleRead = () => resolve(respond(draftRound()));
                        });
                }

                const body = path.endsWith('/rounds') ? DRAFT_ROUNDS : path.endsWith('/pulse') ? PULSE : organiserEvent();

                return Promise.resolve(respond(body));
            });

            vi.stubGlobal('fetch', fetch);

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            void queryClient.invalidateQueries({ queryKey: keys.rounds(EVENT_SLUG) });
            await flushPromises();
            expect(releaseStaleRead).not.toBeNull();

            await view.get('[data-testid="pair-again"]').trigger('click');
            await view.get('[data-testid="pair-again-confirm-confirm"]').trigger('click');
            await flushPromises();

            releaseStaleRead!();
            await flushPromises();

            expect(view.find('[data-testid="pairing-30"]').exists()).toBe(true);
            expect(view.find('[data-testid="pairing-19"]').exists()).toBe(false);
        });

        it('reads the round again after a refusal, in case it changed underneath', async () => {
            const fetch = stubApi(routes({ status: 422, body: { message: 'Only a Draft Round can be paired again.' } }));
            const roundReads = () => fetch.mock.calls
                .filter(([url, init]) => String(url).split('?')[0]?.endsWith('/rounds/4') && (init?.method ?? 'GET') === 'GET').length;

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            const before = roundReads();

            await view.get('[data-testid="pair-again"]').trigger('click');
            await view.get('[data-testid="pair-again-confirm-confirm"]').trigger('click');
            await flushPromises();

            expect(roundReads()).toBeGreaterThan(before);
        });

        it('leaves the pairing alone when the organiser thinks better of it', async () => {
            const fetch = stubApi(routes({ status: 200, body: REPAIRED }));

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            await view.get('[data-testid="pair-again"]').trigger('click');
            await view.get('[data-testid="pair-again-confirm-cancel"]').trigger('click');
            await flushPromises();

            expect(fetch.mock.calls.some(([, init]) => init?.method === 'POST')).toBe(false);
            expect(view.find('[data-testid="pairing-19"]').exists()).toBe(true);
        });

        it('shows the refusal and keeps the pairing on screen', async () => {
            stubApi(routes({ status: 422, body: { message: 'There are too few Attendees to pair a Round.' } }));

            const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
            await flushPromises();

            await view.get('[data-testid="pair-again"]').trigger('click');
            await view.get('[data-testid="pair-again-confirm-confirm"]').trigger('click');
            await flushPromises();

            expect(view.get('[data-testid="draft-actions-problem"]').text()).toContain('There are too few Attendees to pair a Round.');
            expect(view.find('[data-testid="pairing-19"]').exists()).toBe(true);
            expect(view.find('[data-testid="paired-again"]').exists()).toBe(false);
        });
    });

    it('does nothing when the organiser thinks better of it', async () => {
        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound() },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="publish-round"]').trigger('click');
        await view.get('[data-testid="publish-round-confirm-cancel"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([, init]) => init?.method === 'POST')).toBe(false);
        expect(view.find('[data-testid="draft-badge"]').exists()).toBe(true);
    });

    it('shows the refusal when the api will not publish it', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4/publish`]: {
                status: 422,
                body: { message: 'The field has changed since Round 2 was paired. Pair it again before publishing.' },
            },
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound() },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="publish-round"]').trigger('click');
        await view.get('[data-testid="publish-round-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="draft-actions-problem"]').text())
            .toContain('The field has changed since Round 2 was paired.');
        expect(view.find('[data-testid="draft-badge"]').exists()).toBe(true);
    });

    it('leaves rematches out of the summary when there are none', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: {
                status: 200,
                body: draftRound({ games: ROUND.data.games.filter((game) => !game.is_bye).map((game) => ({ ...game, is_rematch: false })) }),
            },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="draft-summary"]').text()).toBe('2 games \u00b7 0 byes');
    });

    it.each([
        ['on a live round', 'live', 'active', true],
        ['on a cancelled event', 'draft', 'cancelled', true],
        ['to a reader who does not run the event', 'draft', 'active', false],
    ])('offers nothing %s', async (_case, roundStatus, eventStatus, organises) => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: draftRound({ status: roundStatus }) },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: DRAFT_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organises ? organiserEvent(eventStatus) : eventBody(eventStatus) },
        });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(true);
        expect(view.find('[data-testid="draft-actions"]').exists()).toBe(false);
    });
});

describe('an organiser following a live round', () => {
    function liveRound(games: unknown[]) {
        return { data: { ...ROUND.data, games } };
    }

    function game(id: number, table: number, reported: boolean) {
        return {
            id,
            table_number: table,
            is_bye: false,
            result: { submitted_at: reported ? '2026-09-12T14:05:00Z' : null, is_flagged: false },
            attendees: [
                { id: id * 10, name: `Team ${id} A`, is_winner: false, members: [], scores: {} },
                { id: id * 10 + 1, name: `Team ${id} B`, is_winner: false, members: [], scores: {} },
            ],
        };
    }

    const BYE = ROUND.data.games[0];

    function routes(games: unknown[], event: unknown = organiserEvent()) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: liveRound(games) },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: event },
        };
    }

    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('sees how many games are still to report, not counting the bye', async () => {
        stubApi(routes([game(1, 1, true), game(2, 2, false), game(3, 3, false), BYE]));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="report-summary"]').text()).toBe('2 of 3 still to report');
    });

    const MIXED = [game(1, 1, true), game(2, 2, false), game(3, 3, false), BYE];

    function shown(view: ReturnType<typeof mountView>): string[] {
        return view.findAll('[data-testid^="pairing-"]')
            .map((node) => node.attributes('data-testid') ?? '')
            .filter((testid) => /^pairing-\d+$/.test(testid));
    }

    it('lists only the games without a result, and never the bye, once asked', async () => {
        stubApi(routes(MIXED));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(shown(view)).toEqual(['pairing-1', 'pairing-2', 'pairing-3', 'pairing-21']);

        await view.get('[data-testid="only-outstanding"]').setValue(true);
        await flushPromises();

        expect(shown(view)).toEqual(['pairing-2', 'pairing-3']);
    });

    it('narrows the games still to report by team name too', async () => {
        stubApi(routes(MIXED));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="only-outstanding"]').setValue(true);
        await flushPromises();
        await view.get('[data-testid="game-search"]').setValue('team 3');

        expect(shown(view)).toEqual(['pairing-3']);

        await view.get('[data-testid="game-search"]').setValue('team 1');

        expect(shown(view)).toEqual([]);
        // Team 1 is in the Round; it has reported, which is what hid it.
        expect(view.get('[data-testid="pairings-unmatched"]').text()).toBe('No team still to report matches “team 1”.');
    });

    it('keeps the switch and the address in step', async () => {
        stubApi(routes(MIXED));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="only-outstanding"]').setValue(true);
        await flushPromises();

        expect(router.currentRoute.value.query.outstanding).toBe('1');

        await view.get('[data-testid="only-outstanding"]').setValue(false);
        await flushPromises();

        expect(router.currentRoute.value.query.outstanding).toBeUndefined();

        // Arriving at the filtered address with the screen already open turns it on.
        await router.push(`/events/${EVENT_SLUG}/rounds/4?outstanding=1`);
        await flushPromises();

        expect(shown(view)).toEqual(['pairing-2', 'pairing-3']);
    });

    it('starts filtered when the organise hub sent them to chase results', async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4?outstanding=1`);
        stubApi(routes(MIXED));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect((view.get('[data-testid="only-outstanding"]').element as HTMLInputElement).checked).toBe(true);
        expect(shown(view)).toEqual(['pairing-2', 'pairing-3']);
    });

    it('says everything is in, and offers no filter, once every game has reported', async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4?outstanding=1`);
        stubApi(routes([game(1, 1, true), game(2, 2, true), BYE]));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="report-summary"]').text()).toBe('All 2 reported');
        expect(view.find('[data-testid="only-outstanding"]').exists()).toBe(false);
        expect(shown(view)).toEqual(['pairing-1', 'pairing-2', 'pairing-21']);
    });

    it('shows a Player none of it', async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4?outstanding=1`);
        stubApi(routes(MIXED, eventBody()));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="report-summary"]').exists()).toBe(false);
        expect(view.find('[data-testid="only-outstanding"]').exists()).toBe(false);
        expect(shown(view)).toHaveLength(4);
    });
});

describe('an organiser taking back a live round', () => {
    const LIVE_ROUNDS = {
        data: [
            { id: 3, number: 1, name: 'Round 1', status: 'live', is_current: false },
            { id: 4, number: 2, name: null, status: 'live', is_current: true },
        ],
    };

    /** Round 2, published and not yet played on. */
    function unplayed(status = 'live') {
        return {
            data: {
                ...ROUND.data,
                status,
                games: ROUND.data.games.map((game) => ({ ...game, result: { submitted_at: null, is_flagged: false } })),
            },
        };
    }

    function routes(overrides: Record<string, { status: number; body?: unknown }> = {}) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: unplayed() },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: LIVE_ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: organiserEvent() },
            ...overrides,
        };
    }

    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('unpublishes it after asking, and stays on it as a draft', async () => {
        let unpublished = false;
        const fetch = vi.fn((url: string, init?: RequestInit) => {
            const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
            const method = (init?.method ?? 'GET').toUpperCase();

            if (method === 'DELETE' && path.endsWith('/rounds/4/publish')) {
                unpublished = true;
            }

            const body = path.endsWith('/rounds/4') || path.endsWith('/rounds/4/publish')
                ? unplayed(unpublished ? 'draft' : 'live')
                : path.endsWith('/rounds')
                    ? { data: LIVE_ROUNDS.data.map((round) => round.id === 4 && unpublished ? { ...round, status: 'draft', is_current: false } : round) }
                    : path.endsWith('/pulse') ? PULSE : organiserEvent();

            return Promise.resolve({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });
        });

        vi.stubGlobal('fetch', fetch);

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="unpublish-round"]').trigger('click');

        const dialog = view.get('[data-testid="unpublish-round-confirm"]');
        expect(dialog.get('h2').text()).toBe('Unpublish Round 2?');
        expect(dialog.text()).toContain('Players stop seeing these pairings until you publish again.');

        await view.get('[data-testid="unpublish-round-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url, init]) => String(url).endsWith('/rounds/4/publish') && init?.method === 'DELETE')).toBe(true);
        expect(router.currentRoute.value.params.roundId).toBe('4');
        expect(view.find('[data-testid="draft-badge"]').exists()).toBe(true);
        expect(view.find('[data-testid="draft-actions"]').exists()).toBe(true);
        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(false);
    });

    it('shows the refusal when the api will not unpublish it', async () => {
        stubApi(routes({
            [`/api/events/${EVENT_SLUG}/rounds/4/publish`]: {
                status: 422,
                body: { message: 'Round 2 has results in, so it cannot be unpublished.' },
            },
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="unpublish-round"]').trigger('click');
        await view.get('[data-testid="unpublish-round-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="live-actions-problem"]').text()).toContain('Round 2 has results in');
        expect(view.find('[data-testid="draft-badge"]').exists()).toBe(false);
    });

    it('still says why once the round it re-reads can no longer be unpublished', async () => {
        let refused = false;
        const fetch = vi.fn((url: string, init?: RequestInit) => {
            const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';

            if (init?.method === 'DELETE' && path.endsWith('/rounds/4/publish')) {
                refused = true;

                return Promise.resolve({
                    ok: false,
                    status: 422,
                    headers: new Headers(),
                    json: () => Promise.resolve({ message: 'Round 2 has results in, so it cannot be unpublished.' }),
                });
            }

            // A Player reported while the Organiser was deciding.
            const body = path.endsWith('/rounds/4')
                ? (refused ? ROUND : unplayed())
                : path.endsWith('/rounds') ? LIVE_ROUNDS : path.endsWith('/pulse') ? PULSE : organiserEvent();

            return Promise.resolve({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });
        });

        vi.stubGlobal('fetch', fetch);

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        await view.get('[data-testid="unpublish-round"]').trigger('click');
        await view.get('[data-testid="unpublish-round-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(false);
        expect(view.get('[data-testid="live-actions-problem"]').text()).toContain('Round 2 has results in');
    });

    it('waits for the rounds of a round robin before offering it', async () => {
        stubApi(routes({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...organiserEvent().data, pairing_format: 'round_robin' } } },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 500, body: { message: 'Server Error' } },
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(false);
    });

    it('offers it on an earlier live round outside a round robin', async () => {
        stubApi(routes({
            [`/api/events/${EVENT_SLUG}/rounds`]: {
                status: 200,
                body: { data: [...LIVE_ROUNDS.data, { id: 5, number: 3, name: null, status: 'live', is_current: false }] },
            },
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(true);
    });

    it.each([
        ['once a result is in', { round: ROUND }],
        ['on a round robin round with a later one live', {
            event: { data: { ...organiserEvent().data, pairing_format: 'round_robin' } },
            rounds: { data: [...LIVE_ROUNDS.data, { id: 5, number: 3, name: null, status: 'live', is_current: false }] },
        }],
        ['on a cancelled event', { event: organiserEvent('cancelled') }],
        ['to a reader who does not run the event', { event: eventBody() }],
    ])('is not offered %s', async (_case, given: { round?: unknown; event?: unknown; rounds?: unknown }) => {
        stubApi(routes({
            ...(given.round === undefined ? {} : { [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: given.round } }),
            ...(given.rounds === undefined ? {} : { [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: given.rounds } }),
            ...(given.event === undefined ? {} : { [`/api/events/${EVENT_SLUG}`]: { status: 200, body: given.event } }),
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(true);
        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(false);
    });

    it('is offered on the latest live round of a round robin', async () => {
        stubApi(routes({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...organiserEvent().data, pairing_format: 'round_robin' } } },
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="unpublish-round"]').exists()).toBe(true);
    });
});

describe('allegiances on a round', () => {
    const SIDED = {
        data: {
            ...ROUND.data,
            games: ROUND.data.games.map((game) => ({
                ...game,
                attendees: game.attendees.map((attendee, index) => ({ ...attendee, allegiance: index === 0 ? 'loyalist' : 'traitor' })),
            })),
        },
    };

    function routes(event: unknown, round: unknown = SIDED) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: round },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: event },
        };
    }

    function withAllegiance(event: { data: Record<string, unknown> }, opposed: boolean) {
        return { data: { ...event.data, requires_allegiance: opposed } };
    }

    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('shows a Player which side each team fights for, where the event opposes them', async () => {
        stubApi(routes(withAllegiance(eventBody(), true)));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        const game = view.get('[data-testid="pairing-19"]');
        expect(game.get('[data-testid="pairing-team-9"] [data-testid="allegiance-loyalist"]').text()).toBe('Loyalist');
        expect(game.get('[data-testid="pairing-team-10"] [data-testid="allegiance-traitor"]').text()).toBe('Traitor');
        expect(view.get('[data-testid="pairing-21"]').find('[data-testid="allegiance-loyalist"]').exists()).toBe(true);
    });

    it('shows an organiser the sides on a draft too', async () => {
        stubApi(routes(withAllegiance(organiserEvent(), true), { data: { ...SIDED.data, status: 'draft' } }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.findAll('[data-testid="pairing-19"] [data-testid^="allegiance-"]')).toHaveLength(2);
    });

    it('draws the games only once it knows whether to draw sides, so nothing shifts', async () => {
        let releaseEvent: (() => void) | null = null;
        const respond = (body: unknown) => ({ ok: true, status: 200, headers: new Headers(), json: () => Promise.resolve(body) });

        vi.stubGlobal('fetch', vi.fn((url: string) => {
            const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';

            if (path.endsWith(`/events/${EVENT_SLUG}`)) {
                return new Promise((resolve) => {
                    releaseEvent = () => resolve(respond(withAllegiance(eventBody(), true)));
                });
            }

            return Promise.resolve(respond(path.endsWith('/rounds/4') ? SIDED : path.endsWith('/rounds') ? ROUNDS : PULSE));
        }));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(false);

        releaseEvent!();
        await flushPromises();

        expect(view.find('[data-testid="pairing-19"] [data-testid="allegiance-loyalist"]').exists()).toBe(true);
    });

    it('draws a compact badge in the listing, to leave the names their room', async () => {
        stubApi(routes(withAllegiance(eventBody(), true)));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="pairing-19"] [data-testid="allegiance-loyalist"]').attributes('data-size')).toBe('sm');
    });

    it('shows no sides where the event does not oppose them', async () => {
        stubApi(routes(withAllegiance(eventBody(), false)));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(true);
        expect(view.find('[data-testid^="allegiance-"]').exists()).toBe(false);
    });
});

describe('standing positions on a swiss draft', () => {
    const DRAFT = { data: { ...ROUND.data, status: 'draft' } };

    const STANDINGS = {
        data: [
            { id: 1, position: 1, movement: null, attendee: { id: 12, name: 'First Table', members: [] }, scores: [] },
            { id: 2, position: 2, movement: null, attendee: { id: 9, name: 'Sons of Terra', members: [] }, scores: [] },
            { id: 3, position: 3, movement: null, attendee: { id: 10, name: 'The Warmaster\'s Own', members: [] }, scores: [] },
            { id: 4, position: 3, movement: null, attendee: { id: 13, name: 'Also First Table', members: [] }, scores: [] },
            { id: 5, position: 11, movement: null, attendee: { id: 11, name: 'Odd One Out', members: [] }, scores: [] },
        ],
    };

    function swiss(event: { data: Record<string, unknown> }, format = 'swiss') {
        return { data: { ...event.data, pairing_format: format } };
    }

    function routes(event: unknown, round: unknown = DRAFT) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds/4`]: { status: 200, body: round },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: ROUNDS },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: STANDINGS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: PULSE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: event },
        };
    }

    beforeEach(async () => {
        await router.push(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('shows an organiser where each team stands, and which places are shared', async () => {
        stubApi(routes(swiss(organiserEvent())));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.get('[data-testid="pairing-team-9"] [data-testid="standing-position"]').text()).toBe('2nd');

        const shared = view.get('[data-testid="pairing-team-10"] [data-testid="standing-position"]');
        expect(shared.get('[aria-hidden="true"]').text()).toBe('=3rd');
        expect(shared.get('.sr-only').text()).toBe('Joint 3rd');

        expect(view.get('[data-testid="pairing-team-11"] [data-testid="standing-position"]').text()).toBe('11th');
    });

    it.each([
        ['to a reader who does not run the event', swiss(eventBody()), DRAFT],
        ['on a live round', swiss(organiserEvent()), ROUND],
        ['in a format not paired from the standings', swiss(organiserEvent(), 'random'), DRAFT],
        ['before anybody has played', swiss(organiserEvent()), { data: { ...DRAFT.data, id: 4, number: 1 } }],
    ])('shows no positions %s', async (_case, event, round) => {
        const fetch = stubApi(routes(event, round));

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(true);
        expect(view.find('[data-testid="standing-position"]').exists()).toBe(false);
        // Not merely hidden: the Standings are not asked for.
        expect(fetch.mock.calls.some(([url]) => String(url).includes('/standings'))).toBe(false);
    });

    it('shows no positions where the event has no standings yet', async () => {
        stubApi({ ...routes(swiss(organiserEvent())), [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: { data: [] } } });

        const view = mountView(RoundView, { eventSlug: EVENT_SLUG, roundId: '4' });
        await flushPromises();

        expect(view.find('[data-testid="pairings"]').exists()).toBe(true);
        expect(view.find('[data-testid="standing-position"]').exists()).toBe(false);
    });
});
