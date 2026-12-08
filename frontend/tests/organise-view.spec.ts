import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Router } from 'vue-router';

import { createApiClient } from '@/api';
import { keys } from '@/api/keys';
import { InMemoryTokenStorage } from '@/api/token-storage';
import AppLinkRow from '@/components/AppLinkRow.vue';
import { createAppRouter } from '@/router';
import { useSessionStore } from '@/stores/session';
import OrganiseView from '@/views/OrganiseView.vue';

const EVENT_SLUG = 'london-grand-tournament';

function eventBody(organise = true, roundCount: number | null = null) {
    return {
        data: {
            round_count: roundCount,
            id: 1,
            name: 'London Grand Tournament',
            slug: EVENT_SLUG,
            description: null,
            status: 'active',
            starts_at: null,
            ends_at: null,
            max_attendees: null,
            attendee_size: 2,
            requires_allegiance: true,
            registration_mode: 'open',
            registration_closes_at: null,
            is_full: false,
            game_system: null,
            venue: { name: null, address: null, city: null, country: null },
            documents: [],
            viewer: {
                is_organiser: organise,
                is_lead_organiser: organise,
                is_attendee: false,
                attendee_id: null,
                permissions: { organise, register: false, manage_organisers: organise },
            },
        },
    };
}

function pairing(overrides: Record<string, unknown> = {}) {
    return {
        id: 18,
        table_number: 1,
        is_bye: false,
        is_rematch: false,
        result: { submitted_at: null, is_flagged: false },
        attendees: [
            { id: 9, name: 'Sons of Terra', allegiance: 'loyalist', members: [], scores: {} },
            { id: 10, name: 'The Warmaster\'s Own', allegiance: 'traitor', members: [], scores: {} },
        ],
        ...overrides,
    };
}

const STANDINGS = {
    data: [
        { id: 1, position: 1, attendee: { id: 9, name: 'Sons of Terra' }, scores: [] },
        { id: 2, position: 4, attendee: { id: 10, name: 'The Warmaster\'s Own' }, scores: [] },
    ],
};

const NOT_FOUND = { status: 404, body: { message: 'Not Found.' } };

function stubApi(routes: Record<string, { status: number; body?: unknown }>) {
    const fetch = vi.fn((url: string, init?: RequestInit) => {
        const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
        const method = (init?.method ?? 'GET').toUpperCase();
        const match = Object.entries(routes).find(([pattern]) => {
            const [verb, endpoint] = /^[A-Z]+ /.test(pattern) ? pattern.split(' ') : [null, pattern];

            return (verb === null || verb === method) && path.endsWith(String(endpoint));
        });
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

function mountView() {
    return mount(OrganiseView as never, ({
        props: { eventSlug: EVENT_SLUG },
        global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]] },
    }) as never);
}

beforeEach(async () => {
    window.localStorage.clear();
    pinia = createPinia();
    setActivePinia(pinia);

    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    router = createAppRouter();

    const storage = new InMemoryTokenStorage();
    storage.write('a-token');
    createApiClient(router, { baseUrl: 'https://api.test', storage });

    await router.push(`/events/${EVENT_SLUG}/organise`);
    await router.isReady();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('who may run an event', () => {
    it('points at the event settings without putting them on the round-running screen', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() } });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="settings-link"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/organise/settings`);
    });

    it('leads to the event format, and leaves places to it', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() } });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="format-link"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/organise/format`);
        expect(view.get('[data-testid="settings-link"]').text()).not.toContain('places');
    });

    it('is not there at all for a reader without the permission', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(false) },
        });

        const view = mountView();
        await flushPromises();

        // The same answer as an Event that does not exist: whether someone
        // else's Event has an organiser screen is not this reader's business.
        expect(view.find('[data-testid="missing"]').exists()).toBe(true);
        expect(view.find('[data-testid="settings-link"]').exists()).toBe(false);
        expect(view.find('[data-testid="rounds-link"]').exists()).toBe(false);
    });

    it('shows the hub to an organiser', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="missing"]').exists()).toBe(false);
        expect(view.find('[data-testid="rounds-link"]').exists()).toBe(true);
    });
});

describe('what is holding up the next round', () => {
    const LIVE_ROUNDS = { data: [{ id: 3, number: 1, name: 'Round 1', status: 'live', is_current: true }] };

    function withLiveRound(games: unknown[]) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds/3`]: {
                status: 200,
                body: { data: { id: 3, number: 1, name: 'Round 1', status: 'live', score_types: [], games } },
            },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: LIVE_ROUNDS },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: STANDINGS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: { id: 3, number: 1 }, rounds: 'a', standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        };
    }

    it('says nothing is being played before the first round is published', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Nothing being played');
    });

    it('counts the tables still playing in the rounds row', async () => {
        stubApi(withLiveRound([
            pairing({ id: 18, table_number: 1, result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
            pairing({ id: 19, table_number: 5 }),
            pairing({ id: 20, table_number: 6 }),
        ]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Round 1 \u00b7 2 to go');
    });

    it('leads to the round being played, filtered to the games still to report', async () => {
        stubApi(withLiveRound([
            pairing({ id: 18, table_number: 1, result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
            pairing({ id: 19, table_number: 5 }),
        ]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/rounds/3?outstanding=1`);
    });

    it('leads to the round filtered until it knows every game has reported', async () => {
        stubApi({
            ...withLiveRound([]),
            [`/api/events/${EVENT_SLUG}/rounds/3`]: { status: 500, body: { message: 'Server Error' } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/rounds/3?outstanding=1`);
        expect(view.get('[data-testid="rounds-link"]').text()).not.toContain('all reported');
    });

    it('leads to the round unfiltered once every game has reported', async () => {
        stubApi(withLiveRound([
            pairing({ id: 18, table_number: 1, result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
        ]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').attributes('href')).toBe(`/events/${EVENT_SLUG}/rounds/3`);
    });

    it('never counts a bye, since nobody can report one', async () => {
        stubApi(withLiveRound([
            pairing({ id: 18, table_number: 1, result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
            pairing({ id: 21, table_number: null, is_bye: true, attendees: [] }),
        ]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('all reported');
    });

    it('says so when every table has reported', async () => {
        stubApi(withLiveRound([
            pairing({ result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
        ]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Round 1 \u00b7 all reported');
    });

    it('follows the round being played when every round is already published', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/rounds/4`]: {
                status: 200,
                body: { data: { id: 4, number: 2, name: null, status: 'live', score_types: [], games: [pairing({ id: 19 })] } },
            },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [
                { id: 3, number: 1, name: null, status: 'live', is_current: false },
                { id: 4, number: 2, name: null, status: 'live', is_current: true },
                { id: 5, number: 3, name: null, status: 'live', is_current: false },
            ] } },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: STANDINGS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: { id: 4, number: 2 }, rounds: 'a', standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true, 3) },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Round 2 of 3 \u00b7 1 to go');
    });

    it('says how far through the event the round is, where the number of rounds is known', async () => {
        stubApi({
            ...withLiveRound([pairing({ id: 19, table_number: 5 })]),
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true, 5) },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Round 1 of 5 \u00b7 1 to go');
    });
});

describe('scoring a bye', () => {
    beforeEach(() => {
        useSessionStore().viewer = {
            id: 12,
            public_name: 'Ada Lovelace',
            email: 'ada@example.com',
            is_claimed: true,
            email_verified: true,
            unread_notifications_count: 0,
        };
    });

    /** An Event scored on anything but Victory Points, with Match Points worked out from it. */
    const SCORE_TYPES = [
        { slug: 'kill-points', name: 'Kill Points', abbreviation: 'KP', is_primary: true, is_derived: false },
        { slug: 'match-points', name: 'Match Points', abbreviation: 'MP', is_primary: false, is_derived: true },
        { slug: 'secondary-objectives', name: 'Secondary Objectives', abbreviation: 'SO', is_primary: false, is_derived: false },
    ];

    function withBye() {
        const games = [
            pairing({ id: 18, table_number: 1, result: { submitted_at: '2026-09-12T12:00:00Z', is_flagged: false } }),
            pairing({
                id: 21,
                table_number: null,
                is_bye: true,
                attendees: [{ id: 11, name: 'Odd One Out', allegiance: 'loyalist', members: [], scores: {} }],
            }),
        ];

        return {
            [`/api/events/${EVENT_SLUG}/rounds/3`]: {
                status: 200,
                body: { data: { id: 3, number: 1, name: 'Round 1', status: 'live', score_types: SCORE_TYPES, games } },
            },
            [`/api/events/${EVENT_SLUG}/rounds`]: {
                status: 200,
                body: { data: [{ id: 3, number: 1, name: 'Round 1', status: 'live', is_current: true }] },
            },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: STANDINGS },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: { id: 3, number: 1 }, rounds: 'a', standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        };
    }

    it('still shows a cancelled event to its organisers, but offers nothing that would change it', async () => {
        stubApi({
            ...withBye(),
            [`/api/events/${EVENT_SLUG}/flags`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, status: 'cancelled' } } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="rounds-link"]').text()).toContain('Round 1');
        expect(view.find('[data-testid="flags-link"]').exists()).toBe(true);
        expect(view.find('[data-testid="settings-link"]').exists()).toBe(false);
        expect(view.find('[data-testid="format-link"]').exists()).toBe(false);
        expect(view.find('[data-testid="bye-21"]').exists()).toBe(false);
    });

    it('offers the bye its own points entry, saying the win is already counted', async () => {
        stubApi(withBye());

        const view = mountView();
        await flushPromises();

        const bye = view.get('[data-testid="bye-21"]');

        expect(bye.text()).toContain('Odd One Out');
        expect(bye.text()).toContain('win');
    });

    it('sends every column the Event is scored on for the bye Attendee alone, and nothing worked out from them', async () => {
        const fetch = stubApi({
            ...withBye(),
            [`/api/events/${EVENT_SLUG}/games/21/result`]: { status: 200, body: { data: {} } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="score-input-11-match-points"]').exists()).toBe(false);

        await view.get('[data-testid="score-input-11-kill-points"]').setValue('60');
        expect(view.get('[data-testid="save-bye-21"]').attributes('disabled')).toBeDefined();

        await view.get('[data-testid="score-input-11-secondary-objectives"]').setValue('4');
        await view.get('[data-testid="save-bye-21"]').trigger('click');
        await flushPromises();

        const saved = fetch.mock.calls.find(([url]) => String(url).endsWith('/games/21/result'))!;
        expect(saved[1]?.method).toBe('POST');
        expect(JSON.parse(saved[1]?.body as string)).toEqual({ scores: { 11: { 'kill-points': 60, 'secondary-objectives': 4 } } });
    });

    it('corrects a bye whose result is already in, rather than submitting it again', async () => {
        const routes = withBye();
        const round = routes[`/api/events/${EVENT_SLUG}/rounds/3`].body as { data: { games: { result: unknown }[] } };
        round.data.games[1]!.result = { submitted_at: '2026-09-12T12:10:00Z', is_flagged: false };

        const fetch = stubApi({
            ...routes,
            [`/api/events/${EVENT_SLUG}/games/21/result`]: { status: 200, body: { data: {} } },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="score-input-11-kill-points"]').setValue('60');
        await view.get('[data-testid="score-input-11-secondary-objectives"]').setValue('4');
        await view.get('[data-testid="save-bye-21"]').trigger('click');
        await flushPromises();

        const saved = fetch.mock.calls.find(([url]) => String(url).endsWith('/games/21/result'))!;
        expect(saved[1]?.method).toBe('PUT');
    });

    it('says so when another Organiser entered the bye first', async () => {
        stubApi({
            ...withBye(),
            [`/api/events/${EVENT_SLUG}/games/21/result`]: {
                status: 409,
                body: {
                    message: 'A result has already been submitted for this game. Flag it if it needs correcting.',
                    data: {
                        id: 21,
                        is_bye: true,
                        result: { submitted_at: '2026-09-12T12:10:00Z', submitted_by: { id: 99, name: 'Grace Hopper' }, edited_at: null, is_flagged: false },
                        attendees: [{ id: 11, name: 'Odd One Out', scores: { 'kill-points': 50, 'secondary-objectives': 2 } }],
                    },
                },
            },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="score-input-11-kill-points"]').setValue('60');
        await view.get('[data-testid="score-input-11-secondary-objectives"]').setValue('4');
        await view.get('[data-testid="save-bye-21"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="organise-problem"]').text()).toContain('entered this result first');
        expect(view.find('[data-testid="bye-saved-21"]').exists()).toBe(false);
    });

    it('rereads the round after losing the race, so the next save corrects the bye rather than submitting it again', async () => {
        const fetch = stubApi({
            ...withBye(),
            [`/api/events/${EVENT_SLUG}/games/21/result`]: {
                status: 409,
                body: {
                    message: 'A result has already been submitted for this game. Flag it if it needs correcting.',
                    data: { id: 21, is_bye: true, result: { submitted_at: '2026-09-12T12:10:00Z', submitted_by: { id: 99, name: 'Grace Hopper' }, edited_at: null, is_flagged: false }, attendees: [] },
                },
            },
        });

        const view = mountView();
        await flushPromises();

        const roundReads = () => fetch.mock.calls.filter(([url]) => String(url).endsWith('/rounds/3')).length;
        const before = roundReads();

        await view.get('[data-testid="score-input-11-kill-points"]').setValue('60');
        await view.get('[data-testid="score-input-11-secondary-objectives"]').setValue('4');
        await view.get('[data-testid="save-bye-21"]').trigger('click');
        await flushPromises();

        expect(roundReads()).toBeGreaterThan(before);
    });

    it('says the points were saved, so an Organiser knows before leaving the screen', async () => {
        stubApi({
            ...withBye(),
            [`/api/events/${EVENT_SLUG}/games/21/result`]: { status: 200, body: { data: {} } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="bye-saved-21"]').exists()).toBe(false);

        await view.get('[data-testid="score-input-11-kill-points"]').setValue('60');
        await view.get('[data-testid="score-input-11-secondary-objectives"]').setValue('4');
        await view.get('[data-testid="save-bye-21"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="bye-saved-21"]').text()).toContain('Saved');
    });
});

describe('disputed results from the organiser screen', () => {
    function withFlags(flags: unknown[]) {
        return {
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: STANDINGS },
            [`/api/events/${EVENT_SLUG}/flags`]: { status: 200, body: { data: flags } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        };
    }

    it('says how many results are disputed, so a queue is not somewhere to remember to look', async () => {
        stubApi(withFlags([{ id: 3 }, { id: 4 }]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="flags-link"]').text()).toContain('2');
    });

    it('offers the queue even when nothing is in it', async () => {
        stubApi(withFlags([]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="flags-link"]').text()).toContain('Disputed results');
    });
});

describe('publishing a draft', () => {
    /** A Draft with a venue, a month away, read by its Lead unless told otherwise. */
    function draftBody(overrides: Record<string, unknown> = {}, permissions: Record<string, boolean> = {}) {
        const body = eventBody();
        const inAMonth = new Date(Date.now() + 30 * 24 * 60 * 60 * 1000).toISOString();

        return {
            data: {
                ...body.data,
                status: 'draft',
                starts_at: inAMonth,
                ends_at: inAMonth,
                venue: { name: 'The Hall', address: null, city: 'Croydon', country: 'GB' },
                ...overrides,
                viewer: {
                    ...body.data.viewer,
                    permissions: { ...body.data.viewer.permissions, publish: true, ...permissions },
                },
            },
        };
    }

    it('lets the lead publish once everything it needs is there, after asking', async () => {
        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/publish`]: { status: 200, body: draftBody({ status: 'published' }) },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody() },
        });

        const view = mountView();
        await flushPromises();

        const card = view.get('[data-testid="publish-card"]');
        expect(card.findAll('[data-testid^="publish-check-"][data-met="true"]')).toHaveLength(3);

        await view.get('[data-testid="publish-button"]').trigger('click');

        const dialog = view.get('[data-testid="publish-confirm"]');
        expect(dialog.get('h2').text()).toBe('Publish London Grand Tournament?');
        expect(dialog.text()).toContain('Players will be able to find and enter it.');

        await view.get('[data-testid="publish-confirm-confirm"]').trigger('click');
        await flushPromises();

        const publish = fetch.mock.calls.find(([url]) => String(url).endsWith('/publish'));
        expect(publish?.[1]?.method).toBe('POST');
        expect(view.find('[data-testid="publish-card"]').exists()).toBe(false);
    });

    it('says who may enter, linking to settings, without holding the button', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody({ registration_mode: 'invite_only' }) } });

        const view = mountView();
        await flushPromises();

        const entry = view.get('[data-testid="publish-entry"]');
        expect(entry.text()).toContain('Entry: Invite only');
        expect(entry.get('a').text()).toBe('Change');
        expect(entry.get('a').attributes('href')).toBe(`/events/${EVENT_SLUG}/organise/settings`);
        expect(view.find('[data-testid^="publish-check-registration"]').exists()).toBe(false);
        expect(view.get('[data-testid="publish-button"]').attributes('disabled')).toBeUndefined();
    });

    it('says an open event is open', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody() } });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="publish-entry"]').text()).toContain('Entry: Open');
    });

    it('holds the button until every check passes, pointing at where each is fixed', async () => {
        const yesterday = new Date(Date.now() - 24 * 60 * 60 * 1000).toISOString();

        stubApi({
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: draftBody({
                    starts_at: yesterday,
                    ends_at: yesterday,
                    venue: { name: 'The Hall', address: null, city: null, country: null },
                }),
            },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="publish-check-venue_name"]').attributes('data-met')).toBe('true');

        for (const unmet of ['venue_city', 'ends_at']) {
            const check = view.get(`[data-testid="publish-check-${unmet}"]`);
            expect(check.attributes('data-met')).toBe('false');
            expect(check.get('a').attributes('href')).toBe(`/events/${EVENT_SLUG}/organise/settings`);
        }

        expect(view.get('[data-testid="publish-button"]').attributes('disabled')).toBeDefined();
    });

    it('tells a co-organiser that publishing is the lead\'s', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody({}, { publish: false }) } });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="publish-button"]').attributes('disabled')).toBeDefined();
        expect(view.get('[data-testid="publish-card"]').text()).toContain('Only the lead organiser can publish');
    });

    it('says everything the api refused it for, and leaves the draft as it was', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/publish`]: {
                status: 422,
                body: {
                    message: 'Name the venue before publishing. (and 1 more error)',
                    errors: {
                        venue_name: ['Name the venue before publishing.'],
                        venue_city: ['Say which town or city the venue is in before publishing.'],
                    },
                },
            },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody() },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="publish-button"]').trigger('click');
        await view.get('[data-testid="publish-confirm-confirm"]').trigger('click');
        await flushPromises();

        const problems = view.get('[data-testid="publish-problem"]').findAll('li').map((item) => item.text());
        expect(problems).toEqual([
            'Name the venue before publishing.',
            'Say which town or city the venue is in before publishing.',
        ]);
        expect(view.get('[data-testid="publish-problem"]').text()).not.toContain('more error');
        expect(view.find('[data-testid="publish-card"]').exists()).toBe(true);
    });

    it('is not there once the event is published', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: draftBody({ status: 'published' }) } });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="publish-card"]').exists()).toBe(false);
    });
});

describe('inviting a captain', () => {
    const INVITE_PATH = `/api/events/${EVENT_SLUG}/invites`;

    function inviteBody(name: string | null) {
        return {
            data: {
                id: 7,
                role: 'captain',
                email: 'ada@example.com',
                name,
                is_claimed: false,
                attendee_id: null,
                event: { slug: EVENT_SLUG, name: 'London Grand Tournament', starts_at: null, ends_at: null },
                expires_at: null,
                revoked_at: null,
            },
        };
    }

    it('sends the invite to the address and name given, and says who it went to', async () => {
        const fetch = stubApi({
            [`POST ${INVITE_PATH}`]: { status: 201, body: inviteBody('Ada Lovelace') },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('ada@example.com');
        await view.get('[data-testid="invite-captain-name"]').setValue('Ada Lovelace');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();

        const sent = fetch.mock.calls.find(([url, init]) => String(url).endsWith(INVITE_PATH) && init?.method === 'POST');
        expect(sent?.[1]?.method).toBe('POST');
        expect(JSON.parse(String(sent?.[1]?.body))).toEqual({ email: 'ada@example.com', name: 'Ada Lovelace' });

        expect(view.get('[data-testid="invite-captain-sent"]').text()).toBe('Invite sent to Ada Lovelace.');
        expect(view.get<HTMLInputElement>('[data-testid="invite-captain-email"]').element.value).toBe('');
    });

    it('names the address when no name was given, and sends none', async () => {
        const fetch = stubApi({
            [`POST ${INVITE_PATH}`]: { status: 201, body: inviteBody(null) },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('ada@example.com');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();

        const sent = fetch.mock.calls.find(([url, init]) => String(url).endsWith(INVITE_PATH) && init?.method === 'POST');
        expect(JSON.parse(String(sent?.[1]?.body))).toEqual({ email: 'ada@example.com' });
        expect(view.get('[data-testid="invite-captain-sent"]').text()).toBe('Invite sent to ada@example.com.');
    });

    it('puts an address the api refuses under the email field', async () => {
        stubApi({
            [`POST ${INVITE_PATH}`]: {
                status: 422,
                body: { message: 'The email field must be a valid email address.', errors: { email: ['The email field must be a valid email address.'] } },
            },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('not-an-address');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();

        expect(view.get('[data-testid="invite-captain-form"]').text()).toContain('The email field must be a valid email address.');
        expect(view.find('[data-testid="invite-captain-sent"]').exists()).toBe(false);
    });

    it('says why a draft cannot invite anybody yet', async () => {
        stubApi({
            [`POST ${INVITE_PATH}`]: { status: 422, body: { message: 'Publish the event first.' } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, status: 'draft' } } },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('ada@example.com');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();

        expect(view.get('[data-testid="invite-captain-error"]').text()).toBe('Publish the event first.');
    });

    it('names the account the invite went to, which may not be the name typed', async () => {
        stubApi({
            [`POST ${INVITE_PATH}`]: { status: 201, body: inviteBody('Ada King') },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('ada@example.com');
        await view.get('[data-testid="invite-captain-name"]').setValue('Ada Lovelace');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();

        expect(view.get('[data-testid="invite-captain-sent"]').text()).toBe('Invite sent to Ada King.');
    });

    it('says up front that a draft must be published before anybody can be invited', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, status: 'draft' } } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="invite-captain-form"]').text()).toContain('Invites go out once the event is published.');
    });

    it('is not offered once the event has finished', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, status: 'completed' } } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="invite-captain-form"]').exists()).toBe(false);
    });

    it('starts afresh on another event, carrying over neither the address nor the last confirmation', async () => {
        const OTHER_SLUG = 'another-event';

        stubApi({
            [`POST ${INVITE_PATH}`]: { status: 201, body: inviteBody(null) },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
            [`/api/events/${OTHER_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, slug: OTHER_SLUG } } },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="invite-captain-email"]').setValue('ada@example.com');
        await view.get('[data-testid="invite-captain-form"]').trigger('submit');
        await flushPromises();
        await view.get('[data-testid="invite-captain-email"]').setValue('half-typed@');

        // Already read, as it is after visiting it, so the hub never drops to
        // Loading and nothing about the screen remounts the form by itself.
        queryClient.setQueryData(keys.event(OTHER_SLUG), { ...eventBody().data, slug: OTHER_SLUG });

        await view.setProps({ eventSlug: OTHER_SLUG } as never);
        await flushPromises();

        expect(view.find('[data-testid="invite-captain-sent"]').exists()).toBe(false);
        expect(view.get<HTMLInputElement>('[data-testid="invite-captain-email"]').element.value).toBe('');
    });

    it('is not offered on a cancelled event', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, status: 'cancelled' } } },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="invite-captain-form"]').exists()).toBe(false);
    });
});

describe('captains invited who have not entered', () => {
    const INVITE_PATH = `/api/events/${EVENT_SLUG}/invites`;

    function invite(overrides: Record<string, unknown> = {}) {
        return {
            id: 7,
            role: 'captain',
            email: 'ada@example.com',
            name: 'Ada Lovelace',
            is_claimed: false,
            attendee_id: null,
            sent_at: '2026-09-01T09:30:00Z',
            expires_at: '2026-09-15T18:00:00Z',
            has_expired: false,
            revoked_at: null,
            ...overrides,
        };
    }

    it('lists each by name, or by address when unnamed, with when it went and whether it has expired', async () => {
        stubApi({
            [`GET ${INVITE_PATH}`]: {
                status: 200,
                body: { data: [invite(), invite({ id: 8, name: null, email: 'nameless@example.com', has_expired: true })] },
            },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...eventBody().data, timezone: 'Europe/London' } } },
        });

        const view = mountView();
        await flushPromises();

        const named = view.get('[data-testid="outstanding-invite-7"]');
        expect(named.text()).toContain('Ada Lovelace');
        expect(named.text()).toContain('Sent');
        expect(named.text()).toContain('10:30');
        expect(named.find('[data-testid="outstanding-invite-expired-7"]').exists()).toBe(false);

        const unnamed = view.get('[data-testid="outstanding-invite-8"]');
        expect(unnamed.text()).toContain('nameless@example.com');
        expect(unnamed.get('[data-testid="outstanding-invite-expired-8"]').text()).toBe('Expired');
    });

    it('sends an invite again to the same address, says so, and reads the list afresh', async () => {
        let sentAt = '2026-09-01T09:30:00Z';
        const fetch = vi.fn((url: string, init?: RequestInit) => {
            const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
            const method = (init?.method ?? 'GET').toUpperCase();
            let body: unknown = { message: 'Not Found.' };
            let status = 404;

            if (path.endsWith(INVITE_PATH) && method === 'POST') {
                sentAt = '2026-09-02T12:00:00Z';
                [status, body] = [201, { data: invite({ sent_at: sentAt }) }];
            } else if (path.endsWith(INVITE_PATH)) {
                [status, body] = [200, { data: [invite({ sent_at: sentAt, has_expired: sentAt.startsWith('2026-09-01') })] }];
            } else if (path.endsWith(`/api/events/${EVENT_SLUG}`)) {
                [status, body] = [200, { data: { ...eventBody().data, timezone: 'Europe/London' } }];
            }

            return Promise.resolve({ ok: status < 300, status, headers: new Headers(), json: () => Promise.resolve(body) });
        });
        vi.stubGlobal('fetch', fetch);

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="outstanding-invite-expired-7"]').exists()).toBe(true);

        await view.get('[data-testid="outstanding-invite-resend-7"]').trigger('click');
        await flushPromises();

        const sent = fetch.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
        expect(JSON.parse(String((sent?.[1] as RequestInit).body))).toEqual({ email: 'ada@example.com' });
        expect(view.get('[data-testid="outstanding-invite-resent"]').text()).toBe('Invite sent again to Ada Lovelace.');
        expect(view.get('[data-testid="outstanding-invite-7"]').text()).toContain('13:00');
        expect(view.find('[data-testid="outstanding-invite-expired-7"]').exists()).toBe(false);
    });

    it('lists nobody when every captain invited has entered', async () => {
        stubApi({
            [`GET ${INVITE_PATH}`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="outstanding-invites"]').exists()).toBe(false);
    });
});


describe('publishing every round of a round robin', () => {
    const PUBLISH_ALL = `/api/events/${EVENT_SLUG}/rounds/publish-all`;

    function round(id: number, number: number, status: 'draft' | 'live', isCurrent = false) {
        return { id, number, name: null, status, is_current: isCurrent };
    }

    function roundRobin(rounds: unknown[], format = 'round_robin', roundCount = 3) {
        const body = eventBody(true, roundCount);

        return {
            [`/api/events/${EVENT_SLUG}/rounds/1`]: {
                status: 200,
                body: { data: { ...round(1, 1, 'live', true), score_types: [], games: [] } },
            },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: rounds } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: 'a', standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}/standings`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...body.data, pairing_format: format } } },
        };
    }

    it('publishes every round after asking, and says so', async () => {
        const fetch = stubApi({
            ...roundRobin([round(1, 1, 'draft')]),
            [`POST ${PUBLISH_ALL}`]: {
                status: 200,
                body: { data: [round(1, 1, 'live', true), round(2, 2, 'live'), round(3, 3, 'live')] },
            },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="publish-all-button"]').trigger('click');

        const dialog = view.get('[data-testid="publish-all-confirm"]');
        expect(dialog.get('h2').text()).toBe('Publish every round?');

        await view.get('[data-testid="publish-all-confirm-confirm"]').trigger('click');
        await flushPromises();

        const call = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/rounds/publish-all') && init?.method === 'POST');
        expect(call).toBeDefined();
        expect(view.get('[data-testid="publish-all-done"]').text()).toContain('Every round is published.');
    });

    it('shows the refusal when the api will not publish them', async () => {
        stubApi({
            ...roundRobin([round(1, 1, 'draft')]),
            [`POST ${PUBLISH_ALL}`]: {
                status: 422,
                body: { message: 'The field has changed since Round 1 was paired. Pair it again before publishing.' },
            },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="publish-all-button"]').trigger('click');
        await view.get('[data-testid="publish-all-confirm-confirm"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="publish-all-problem"]').text())
            .toContain('The field has changed since Round 1 was paired.');
    });

    it('is offered once round 1 is paired and while any round is left to publish', async () => {
        stubApi(roundRobin([round(1, 1, 'live', true)]));

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="publish-all-card"]').exists()).toBe(true);
    });

    it.each([
        ['before round 1 is paired', [], 'round_robin'],
        ['once every round is published', [round(1, 1, 'live', true), round(2, 2, 'live'), round(3, 3, 'live')], 'round_robin'],
        ['outside a round robin', [round(1, 1, 'draft')], 'swiss'],
    ])('is not offered %s', async (_case, rounds, format) => {
        stubApi(roundRobin(rounds, format));

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="publish-all-card"]').exists()).toBe(false);
    });
});

describe('pairing the next round', () => {
    const GENERATE = `POST /api/events/${EVENT_SLUG}/rounds`;

    function round(id: number, number: number, status: 'draft' | 'live', isCurrent = false) {
        return { id, number, name: null, status, is_current: isCurrent };
    }

    function withRounds(rounds: unknown[], event: Record<string, unknown> = {}) {
        const body = eventBody(true, 3);

        return {
            [`GET /api/events/${EVENT_SLUG}/rounds/1`]: {
                status: 200,
                body: { data: { ...round(1, 1, 'live', true), score_types: [], games: [] } },
            },
            [`GET /api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: rounds } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: 'a', standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}/flags`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...body.data, pairing_format: 'swiss', ...event } } },
        };
    }

    it('pairs the round after the latest, and opens the draft to review', async () => {
        const fetch = stubApi({
            ...withRounds([round(1, 1, 'live', true)]),
            [GENERATE]: { status: 201, body: { data: { ...round(2, 2, 'draft'), score_types: [], games: [] } } },
        });

        const view = mountView();
        await flushPromises();

        const button = view.get('[data-testid="pair-next-round"]');
        expect(button.text()).toBe('Pair Round 2');

        await button.trigger('click');
        await flushPromises();

        const call = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/rounds') && init?.method === 'POST');
        expect(call).toBeDefined();
        await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('round'));
        expect(router.currentRoute.value.params.roundId).toBe('2');
    });

    it('shows the refusal on the hub when the api will not pair it', async () => {
        stubApi({
            ...withRounds([round(1, 1, 'live', true)]),
            [GENERATE]: { status: 422, body: { message: 'Round 1 still has results outstanding.' } },
        });

        const view = mountView();
        await flushPromises();

        await view.get('[data-testid="pair-next-round"]').trigger('click');
        await flushPromises();

        expect(view.get('[data-testid="pair-next-round-problem"]').text()).toContain('Round 1 still has results outstanding.');
        expect(router.currentRoute.value.name).toBe('organise');
    });

    it('leads the rounds row to a draft waiting to be published, and marks it outstanding', async () => {
        stubApi(withRounds([round(1, 2, 'draft')]));

        const view = mountView();
        await flushPromises();

        const row = view.findAllComponents(AppLinkRow).find((link) => link.props('testid') === 'rounds-link');

        expect(row?.text()).toContain('Round 2 \u00b7 draft, not published');
        expect(row?.props('outstanding')).toBe(true);
        expect(row?.get('a').attributes('href')).toBe(`/events/${EVENT_SLUG}/rounds/1`);
    });

    it('keeps saying what the round being played still owes while a draft waits', async () => {
        const reopened = { ...round(1, 1, 'live', true), score_types: [], games: [pairing()] };

        stubApi({
            ...withRounds([round(1, 1, 'live', true), round(2, 2, 'draft')]),
            [`GET /api/events/${EVENT_SLUG}/rounds/1`]: { status: 200, body: { data: reopened } },
        });

        const view = mountView();
        await flushPromises();

        const row = view.findAllComponents(AppLinkRow).find((link) => link.props('testid') === 'rounds-link');

        expect(row?.text()).toContain('Round 1 of 3 \u00b7 1 to go \u00b7 Round 2 draft');
        expect(row?.props('outstanding')).toBe(true);
        expect(row?.get('a').attributes('href')).toBe(`/events/${EVENT_SLUG}/rounds/2`);
    });

    it('offers round 1 on a published event with no rounds yet', async () => {
        stubApi(withRounds([]));

        const view = mountView();
        await flushPromises();

        expect(view.get('[data-testid="pair-next-round"]').text()).toBe('Pair Round 1');
    });

    it.each([
        ['while the event is a draft', [], { status: 'draft' }],
        ['on a cancelled event', [round(1, 1, 'live', true)], { status: 'cancelled' }],
        ['once the event is completed, whatever its round count', [round(1, 1, 'live', true)], { status: 'completed', round_count: null }],
        ['while a round is waiting to be published', [round(1, 1, 'live', true), round(2, 2, 'draft')], {}],
        ['once every round has been paired', [round(1, 1, 'live'), round(2, 2, 'live'), round(3, 3, 'live', true)], {}],
    ])('is not offered %s', async (_case, rounds, event) => {
        stubApi(withRounds(rounds, event));

        const view = mountView();
        await flushPromises();

        expect(view.find('[data-testid="rounds-link"]').exists()).toBe(true);
        expect(view.find('[data-testid="pair-next-round"]').exists()).toBe(false);
    });
});
