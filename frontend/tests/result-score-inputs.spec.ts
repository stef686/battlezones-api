import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import type { ScoreColumn } from '@/api/rounds';
import ResultScoreInputs from '@/components/ResultScoreInputs.vue';

/** An Event scored on anything but Victory Points, with Match Points worked out from it. */
const COLUMNS: ScoreColumn[] = [
    { slug: 'kill-points', name: 'Kill Points', abbreviation: 'KP', is_primary: true, is_derived: false },
    { slug: 'match-points', name: 'Match Points', abbreviation: 'MP', is_primary: false, is_derived: true },
    { slug: 'secondary-objectives', name: 'Secondary Objectives', abbreviation: 'SO', is_primary: false, is_derived: false },
];

const ATTENDEES = [
    { id: 9, name: 'Mine', scores: { 'kill-points': '12.00', 'match-points': '3.00', 'secondary-objectives': '1.50' } },
    { id: 10, name: 'Theirs', scores: { 'kill-points': '8.00', 'match-points': '0.00', 'secondary-objectives': '4.00' } },
];

function inputsOf(view: ReturnType<typeof mount>): string[] {
    return view.findAll('input').map((input) => input.attributes('data-testid') ?? '');
}

describe('the result score inputs', () => {
    it('offers one required input per submitted Score Type for every team, in the Event\'s order, and none for a derived one', () => {
        const view = mount(ResultScoreInputs, { props: { scoreTypes: COLUMNS, attendees: ATTENDEES, modelValue: null } });

        expect(inputsOf(view)).toEqual([
            'score-input-9-kill-points',
            'score-input-9-secondary-objectives',
            'score-input-10-kill-points',
            'score-input-10-secondary-objectives',
        ]);
        expect(view.findAll('input').every((input) => input.attributes('required') !== undefined)).toBe(true);
        // Scores are stored to two places, so the browser holds a third back.
        expect(view.findAll('input').every((input) => input.attributes('step') === '0.01')).toBe(true);
        expect(view.get('[data-testid="score-input-10-secondary-objectives"]').attributes('aria-label'))
            .toBe('Secondary Objectives, Theirs');
    });

    it('starts blank, and has no result to send until every input holds a number', async () => {
        const view = mount(ResultScoreInputs, { props: { scoreTypes: COLUMNS, attendees: ATTENDEES, modelValue: null } });

        expect(view.findAll('input').map((input) => (input.element as HTMLInputElement).value)).toEqual(['', '', '', '']);

        await view.get('[data-testid="score-input-9-kill-points"]').setValue('12');
        await view.get('[data-testid="score-input-9-secondary-objectives"]').setValue('1.5');
        await view.get('[data-testid="score-input-10-kill-points"]').setValue('0');

        expect(view.emitted('update:modelValue')?.at(-1)?.[0] ?? null).toBeNull();

        await view.get('[data-testid="score-input-10-secondary-objectives"]').setValue('4');

        expect(view.emitted('update:modelValue')?.at(-1)).toEqual([{
            9: { 'kill-points': 12, 'secondary-objectives': 1.5 },
            10: { 'kill-points': 0, 'secondary-objectives': 4 },
        }]);
    });

    it('starts from the stored scores when asked to, so a correction changes only what was wrong', () => {
        const view = mount(ResultScoreInputs, { props: { scoreTypes: COLUMNS, attendees: ATTENDEES, modelValue: null, seeded: true } });

        expect(view.findAll('input').map((input) => (input.element as HTMLInputElement).value)).toEqual(['12', '1.5', '8', '4']);
        expect(view.emitted('update:modelValue')?.at(-1)).toEqual([{
            9: { 'kill-points': 12, 'secondary-objectives': 1.5 },
            10: { 'kill-points': 8, 'secondary-objectives': 4 },
        }]);
    });

    it('has no result to send for an Event with nothing a Player enters, rather than an empty one the API refuses', () => {
        const view = mount(ResultScoreInputs, { props: { scoreTypes: [COLUMNS[1]!], attendees: ATTENDEES, modelValue: null } });

        expect(view.findAll('input')).toHaveLength(0);
        expect(view.emitted('update:modelValue')?.at(-1)?.[0] ?? null).toBeNull();
    });

    it('heads a lone column with its name, and several with their abbreviations', () => {
        const one = mount(ResultScoreInputs, { props: { scoreTypes: [COLUMNS[0]!], attendees: ATTENDEES, modelValue: null } });
        const several = mount(ResultScoreInputs, { props: { scoreTypes: COLUMNS, attendees: ATTENDEES, modelValue: null } });

        expect(one.get('[data-testid="score-heading-kill-points"]').text()).toBe('Kill Points');
        expect(several.get('[data-testid="score-heading-kill-points"]').text()).toContain('KP');
        expect(several.get('[data-testid="score-heading-secondary-objectives"]').text()).toContain('SO');
        expect(several.find('[data-testid="score-heading-match-points"]').exists()).toBe(false);
    });
});
