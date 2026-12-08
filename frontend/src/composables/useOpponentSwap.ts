import { onScopeDispose, ref, toValue, type MaybeRefOrGetter } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { swapPairings } from '@/api/rounds';
import { useDraftRoundWrites } from '@/composables/useDraftRoundWrites';

/** How long the two Games a swap changed stay marked, so the eye finds them. */
const HIGHLIGHT_MS = 1500;

/**
 * Swapping opponents between the Games of a Draft Round, two taps at a time.
 *
 * The Organiser picks two Games and nothing else: which side moves is the
 * API's to decide, since only one exchange is legal. The second pick sends the
 * swap at once, without asking, because swapping the same two Games again
 * undoes it. Selecting stays on after a swap so they chain, until `finish`.
 *
 * A refusal clears the pick, says why, and reads the Round again in case it
 * is no longer a Draft.
 *
 * `locked` holds the picking while another write to the Round (a publish, a
 * pairing again) is on its way, so the two cannot race.
 */
export function useOpponentSwap(
    eventSlug: MaybeRefOrGetter<string>,
    roundId: MaybeRefOrGetter<number>,
    locked: MaybeRefOrGetter<boolean>,
) {
    const client = useApiClient();
    const { replaceRound, rereadRound } = useDraftRoundWrites(eventSlug);

    /** Whether a tap on a Game picks it rather than opening it. */
    const active = ref(false);
    const selected = ref<number | null>(null);
    const sending = ref(false);
    const changed = ref<number[]>([]);
    const problem = ref<string | null>(null);

    let fading: ReturnType<typeof setTimeout> | undefined;

    function start(): void {
        active.value = true;
        problem.value = null;
    }

    function finish(): void {
        active.value = false;
        selected.value = null;
        problem.value = null;
    }

    function cancel(): void {
        selected.value = null;
    }

    async function pick(gameId: number): Promise<void> {
        if (sending.value || toValue(locked)) {
            return;
        }

        problem.value = null;

        if (selected.value === null || selected.value === gameId) {
            selected.value = selected.value === gameId ? null : gameId;

            return;
        }

        const pair: [number, number] = [selected.value, gameId];
        // Taken now: the Organiser may have moved to another Round by the time it answers.
        const round = toValue(roundId);

        sending.value = true;

        try {
            await replaceRound(round, await swapPairings(client, toValue(eventSlug), round, pair));
            mark(pair);
        } catch (caught) {
            problem.value = caught instanceof ApiError ? caught.message : 'Those games could not be swapped.';
            await rereadRound(round);
        } finally {
            selected.value = null;
            sending.value = false;
        }
    }

    function mark(gameIds: number[]): void {
        clearTimeout(fading);
        changed.value = gameIds;
        fading = setTimeout(() => {
            changed.value = [];
        }, HIGHLIGHT_MS);
    }

    onScopeDispose(() => clearTimeout(fading));

    return { active, selected, sending, changed, problem, start, finish, cancel, pick };
}
