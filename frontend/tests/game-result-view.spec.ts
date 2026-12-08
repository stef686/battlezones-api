import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Router } from 'vue-router';

import { createApiClient } from '@/api';
import { InMemoryTokenStorage } from '@/api/token-storage';
import { createAppRouter } from '@/router';
import { useSessionStore } from '@/stores/session';
import GameResultView from '@/views/GameResultView.vue';

const EVENT_SLUG = 'london-grand-tournament';

function eventBody(organise: boolean) {
    return {
        data: {
            id: 1,
            name: 'London Grand Tournament',
            slug: EVENT_SLUG,
            description: null,
            status: 'active',
            starts_at: null,
            ends_at: null,
            max_attendees: null,
            attendee_size: 1,
            requires_allegiance: false,
            registration_closes_at: null,
            is_full: false,
            game_system: null,
            venue: { name: null, address: null, city: null, country: null },
            documents: [],
            viewer: {
                is_organiser: organise,
                is_lead_organiser: false,
                is_attendee: false,
                attendee_id: null,
                permissions: { organise, register: false, manage_organisers: false },
            },
        },
    };
}

const SCORE_TYPES = [
    { slug: 'match-points', name: 'Match Points', abbreviation: 'MP', is_primary: false, is_derived: true },
    { slug: 'victory-points', name: 'Victory Points', abbreviation: 'VP', is_primary: true, is_derived: false },
];

function gameBody(result: Record<string, unknown> | null = null, scores: Record<number, Record<string, string>> = {}, roundStatus = 'live') {
    return {
        data: {
            id: 18,
            table_number: 5,
            is_bye: false,
            round: { id: 4, number: 2, name: null, status: roundStatus },
            score_types: SCORE_TYPES,
            result: result ?? { submitted_at: null, submitted_by: null, edited_at: null, edited_by: null, is_flagged: false },
            attendees: [
                { id: 9, name: 'Sons of Terra', is_winner: false, members: [], scores: scores[9] ?? {} },
                { id: 10, name: 'The Warmaster\'s Own', is_winner: false, members: [], scores: scores[10] ?? {} },
            ],
        },
    };
}

const NOT_FOUND = { status: 404, body: { message: 'Not Found.' } };

function stubApi(routes: Record<string, { status: number; body?: unknown }>) {
    const fetch = vi.fn((url: string, init?: RequestInit) => {
        const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
        const method = init?.method ?? 'GET';
        const match = Object.entries(routes).find(([pattern]) => {
            const [patternMethod, patternPath] = pattern.includes(' ') ? pattern.split(' ') : ['GET', pattern];

            return patternMethod === method && path.endsWith(patternPath!);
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

function stubEverything(organise: boolean, overrides: Record<string, { status: number; body?: unknown }> = {}) {
    return stubApi({
        ...overrides,
        [`/api/events/${EVENT_SLUG}/games/18`]: { status: 200, body: gameBody() },
        [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
        [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(organise) },
    });
}

let router: Router;
let pinia: ReturnType<typeof createPinia>;
let queryClient: QueryClient;

async function mountView() {
    const view = mount(GameResultView as never, ({
        props: { eventSlug: EVENT_SLUG, gameId: '18' },
        global: { plugins: [pinia, router, [VueQueryPlugin, { queryClient }]] },
    }) as never);
    await flushPromises();

    return view;
}

beforeEach(async () => {
    window.localStorage.clear();
    pinia = createPinia();
    setActivePinia(pinia);

    useSessionStore().viewer = {
        id: 12,
        public_name: 'Ada Lovelace',
        email: 'ada@example.com',
        is_claimed: true,
        email_verified: true,
        unread_notifications_count: 0,
    };

    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    router = createAppRouter();

    const storage = new InMemoryTokenStorage();
    storage.write('a-token');
    createApiClient(router, { baseUrl: 'https://api.test', storage });

    await router.push(`/events/${EVENT_SLUG}/games/18/result`);
    await router.isReady();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('who may enter a result', () => {
    it('tells anyone but an organiser the screen is not there', async () => {
        stubEverything(false);

        const view = await mountView();

        expect(view.find('[data-testid="missing"]').exists()).toBe(true);
        expect(view.find('[data-testid="submit-result"]').exists()).toBe(false);
    });
});

describe('submitting a game\'s first result', () => {
    const SUBMITTED = { submitted_at: '2026-09-12T14:05:00Z', submitted_by: { id: 12, name: 'Ada Lovelace' }, edited_at: null, edited_by: null, is_flagged: false };

    it('offers blank inputs for every submitted score type, and none worked out from them', async () => {
        stubEverything(true);

        const view = await mountView();

        expect((view.get('[data-testid="score-input-9-victory-points"]').element as HTMLInputElement).value).toBe('');
        expect(view.find('[data-testid="score-input-9-match-points"]').exists()).toBe(false);
        expect(view.get('[data-testid="submit-result"]').attributes('disabled')).toBeDefined();
    });

    it('submits it as a result rather than a correction, and returns to the game', async () => {
        const fetch = stubEverything(true, {
            [`POST /api/events/${EVENT_SLUG}/games/18/result`]: {
                status: 200,
                body: gameBody(SUBMITTED, { 9: { 'victory-points': '60.00' }, 10: { 'victory-points': '40.00' } }),
            },
        });

        const view = await mountView();

        await view.get('[data-testid="score-input-9-victory-points"]').setValue('60');
        await view.get('[data-testid="score-input-10-victory-points"]').setValue('40');
        await view.get('form').trigger('submit');
        await flushPromises();

        const sent = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/games/18/result') && init?.method === 'POST');
        expect(sent).toBeDefined();
        expect(JSON.parse(sent![1]?.body as string)).toEqual({ scores: { 9: { 'victory-points': 60 }, 10: { 'victory-points': 40 } } });
        await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('game'));
    });

    it('says so when somebody else submitted first, and shows the result that stands', async () => {
        stubEverything(true, {
            [`POST /api/events/${EVENT_SLUG}/games/18/result`]: {
                status: 409,
                body: {
                    message: 'A result has already been submitted for this game. Flag it if it needs correcting.',
                    ...gameBody({ ...SUBMITTED, submitted_by: { id: 30, name: 'Alan Turing' } }, { 9: { 'victory-points': '20.00' }, 10: { 'victory-points': '80.00' } }),
                },
            },
        });

        const view = await mountView();

        await view.get('[data-testid="score-input-9-victory-points"]').setValue('60');
        await view.get('[data-testid="score-input-10-victory-points"]').setValue('40');
        await view.get('form').trigger('submit');
        await flushPromises();

        // An Organiser corrects a Result rather than flagging it, so the API's
        // advice to flag it is not what they are told.
        expect(view.get('[data-testid="game-result-problem"]').text()).toContain('entered this result first');
        expect(view.get('[data-testid="game-result-problem"]').text()).not.toContain('Flag');
        // The Result that stands is what the screen now corrects from.
        expect((view.get('[data-testid="score-input-10-victory-points"]').element as HTMLInputElement).value).toBe('80');
        expect(view.find('[data-testid="submit-result"]').exists()).toBe(false);
        expect(view.find('[data-testid="save-correction"]').exists()).toBe(true);
        expect(router.currentRoute.value.name).toBe('game-result');
    });
});

describe('a game that takes no result yet', () => {
    it('says why rather than offering a form the API would refuse', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/games/18`]: { status: 200, body: gameBody(null, {}, 'draft') },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true) },
        });

        const view = await mountView();

        expect(view.find('[data-testid="game-result-form"]').exists()).toBe(false);
        expect(view.get('[data-testid="game-result-not-open"]').text()).toContain('live');
    });

    it('explains a failed read in words, whatever went wrong', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/games/18`]: { status: 200, body: null },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true) },
        });

        const view = await mountView();

        expect(view.get('[data-testid="game-result-error"]').text()).toBe('That could not be loaded.');
    });
});

describe('correcting a game\'s result', () => {
    const SUBMITTED = { submitted_at: '2026-09-12T14:05:00Z', submitted_by: { id: 30, name: 'Alan Turing' }, edited_at: null, edited_by: null, is_flagged: false, flag: null };
    const FLAG = { reason: 'The scores went in the wrong way round.', flagged_by: { id: 31, name: 'Grace Hopper' }, flagged_at: '2026-09-12T14:20:00Z' };
    const STORED = { 9: { 'match-points': '3.00', 'victory-points': '85.00' }, 10: { 'match-points': '0.00', 'victory-points': '70.00' } };

    function scored(result: Record<string, unknown> = SUBMITTED) {
        return { status: 200, body: gameBody(result, STORED) };
    }

    function stubScored(result: Record<string, unknown> = SUBMITTED, overrides: Record<string, { status: number; body?: unknown }> = {}) {
        return stubApi({
            ...overrides,
            [`/api/events/${EVENT_SLUG}/games/18`]: scored(result),
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true) },
        });
    }

    it('starts from the stored scores, offering none worked out from them', async () => {
        stubScored();

        const view = await mountView();

        expect((view.get('[data-testid="score-input-9-victory-points"]').element as HTMLInputElement).value).toBe('85');
        expect((view.get('[data-testid="score-input-10-victory-points"]').element as HTMLInputElement).value).toBe('70');
        expect(view.find('[data-testid="score-input-9-match-points"]').exists()).toBe(false);
        expect(view.get('[data-testid="save-correction"]').text()).toContain('Save correction');
    });

    it('saves a correction rather than a submission, and returns to the game', async () => {
        const fetch = stubScored(SUBMITTED, {
            [`PUT /api/events/${EVENT_SLUG}/games/18/result`]: scored({ ...SUBMITTED, edited_at: '2026-09-12T15:00:00Z', edited_by: { id: 12, name: 'Ada Lovelace' } }),
        });

        const view = await mountView();

        await view.get('[data-testid="score-input-10-victory-points"]').setValue('90');
        await view.get('form').trigger('submit');
        await flushPromises();

        const sent = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/games/18/result') && init?.method === 'PUT');
        expect(sent).toBeDefined();
        expect(JSON.parse(sent![1]?.body as string)).toEqual({ scores: { 9: { 'victory-points': 85 }, 10: { 'victory-points': 90 } } });
        expect(fetch.mock.calls.some(([, init]) => init?.method === 'POST')).toBe(false);
        await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('game'));
    });

    it('asks on a knockout game who goes through should the result be level, and sends it with the correction', async () => {
        const knockout = gameBody(SUBMITTED, STORED);
        const fetch = stubApi({
            [`PUT /api/events/${EVENT_SLUG}/games/18/result`]: scored(),
            [`/api/events/${EVENT_SLUG}/games/18`]: { status: 200, body: { data: { ...knockout.data, advancing: { attendee_id: 9, needs_choice: false, is_choice_open: false } } } },
            [`/api/events/${EVENT_SLUG}/pulse`]: { status: 200, body: { data: { current_round: null, rounds: null, standings: null, polls: null } } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody(true) },
        });

        const view = await mountView();

        await view.get('[data-testid="score-input-9-victory-points"]').setValue('70');
        await view.get('[data-testid="advancing-if-level"]').setValue('10');
        await view.get('form').trigger('submit');
        await flushPromises();

        const sent = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/games/18/result') && init?.method === 'PUT');
        expect(JSON.parse(sent![1]?.body as string)).toEqual({
            scores: { 9: { 'victory-points': 70 }, 10: { 'victory-points': 70 } },
            advancing_attendee_id: 10,
        });
    });

    it('asks nothing about going through outside a knockout', async () => {
        stubScored();

        const view = await mountView();

        expect(view.find('[data-testid="advancing-if-level"]').exists()).toBe(false);
    });

    it('says why a knockout correction was refused and stays on the form', async () => {
        stubScored(SUBMITTED, {
            [`PUT /api/events/${EVENT_SLUG}/games/18/result`]: { status: 422, body: { message: 'The next round is under way with the original winner.' } },
        });

        const view = await mountView();

        await view.get('[data-testid="score-input-10-victory-points"]').setValue('90');
        await view.get('form').trigger('submit');
        await flushPromises();

        expect(view.get('[data-testid="game-result-problem"]').text()).toBe('The next round is under way with the original winner.');
        expect(router.currentRoute.value.name).not.toBe('game');
    });

    it('shows an open flag above the inputs: why, by whom and when', async () => {
        stubScored({ ...SUBMITTED, is_flagged: true, flag: FLAG });

        const view = await mountView();

        const panel = view.get('[data-testid="open-flag"]');
        expect(panel.text()).toContain('The scores went in the wrong way round.');
        expect(panel.text()).toContain('Grace Hopper');
        expect(panel.get('time').attributes('datetime')).toBe('2026-09-12T14:20:00Z');
        // An Event runs over days, so the day is said as well as the time.
        expect(panel.get('time').text()).toContain('12');
        expect(panel.get('time').text()).toContain('Sep');
    });

    it('rereads the game when closing the flag fails, so a flag closed elsewhere stops being offered', async () => {
        const fetch = stubScored({ ...SUBMITTED, is_flagged: true, flag: FLAG }, {
            [`POST /api/events/${EVENT_SLUG}/games/18/flag/resolve`]: { status: 404, body: { message: 'Not Found.' } },
        });

        const view = await mountView();

        const gameReads = () => fetch.mock.calls.filter(([url, init]) => String(url).endsWith('/games/18') && (init?.method ?? 'GET') === 'GET').length;
        const before = gameReads();

        await view.get('[data-testid="close-flag"]').trigger('click');
        await flushPromises();

        expect(gameReads()).toBeGreaterThan(before);
        expect(view.find('[data-testid="game-result-problem"]').exists()).toBe(true);
    });

    it('shows no flag panel when nothing is flagged', async () => {
        stubScored();

        const view = await mountView();

        expect(view.find('[data-testid="open-flag"]').exists()).toBe(false);
        expect(view.find('[data-testid="close-flag"]').exists()).toBe(false);
    });

    it('closes the flag without sending any scores', async () => {
        const fetch = stubScored({ ...SUBMITTED, is_flagged: true, flag: FLAG }, {
            [`POST /api/events/${EVENT_SLUG}/games/18/flag/resolve`]: { status: 200, body: { data: { id: 5, game_id: 18, reason: FLAG.reason, flagged_at: FLAG.flagged_at, flagged_by: FLAG.flagged_by } } },
        });

        const view = await mountView();

        await view.get('[data-testid="close-flag"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url, init]) => String(url).endsWith('/flag/resolve') && init?.method === 'POST')).toBe(true);
        expect(fetch.mock.calls.some(([, init]) => init?.method === 'PUT')).toBe(false);
        expect(view.get('[data-testid="flag-closed"]').text()).toContain('closed');
    });

    it('leaves the flag open when a correction is saved', async () => {
        const fetch = stubScored({ ...SUBMITTED, is_flagged: true, flag: FLAG }, {
            [`PUT /api/events/${EVENT_SLUG}/games/18/result`]: scored({ ...SUBMITTED, is_flagged: true, flag: FLAG }),
        });

        const view = await mountView();

        await view.get('form').trigger('submit');
        await flushPromises();

        expect(fetch.mock.calls.some(([url]) => String(url).endsWith('/flag/resolve'))).toBe(false);
    });
});
