/**
 * A number as English says its place: 1st, 2nd, 3rd, 4th, 11th, 21st, 112th.
 *
 * The teens take "th" whatever they end in, which is why the last two digits
 * are asked before the last one.
 */
export function ordinal(value: number): string {
    const lastTwo = value % 100;

    if (lastTwo >= 11 && lastTwo <= 13) {
        return `${value}th`;
    }

    return `${value}${{ 1: 'st', 2: 'nd', 3: 'rd' }[value % 10] ?? 'th'}`;
}
