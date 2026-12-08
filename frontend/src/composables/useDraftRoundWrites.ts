import { useQueryClient } from '@tanstack/vue-query';
import { toValue, type MaybeRefOrGetter } from 'vue';

import { keys } from '@/api/keys';
import type { RoundDetail } from '@/api/rounds';

/**
 * What every change an Organiser makes to a Round does with the API's answer.
 *
 * Publishing, pairing again and swapping all answer with the Round as it now
 * is, and all of them can be refused because the Round changed underneath the
 * screen. Both halves are written once here, so a fourth action cannot forget
 * either.
 */
export function useDraftRoundWrites(eventSlug: MaybeRefOrGetter<string>, roundId: MaybeRefOrGetter<number>) {
    const queryClient = useQueryClient();

    const roundKey = () => keys.round(toValue(eventSlug), toValue(roundId));

    /**
     * Put the Round the API answered with on screen.
     *
     * A read of this Round already on its way — the pulse retires every Round
     * while the Event is active — is called off first: it would land after
     * this and put back the Pairing just replaced, which the Organiser could
     * then publish without ever having seen it.
     */
    async function replaceRound(round: RoundDetail): Promise<void> {
        await queryClient.cancelQueries({ queryKey: roundKey(), exact: true });
        queryClient.setQueryData(roundKey(), round);
    }

    /**
     * Read the Round and the list of Rounds again after a refusal: some mean
     * the Round changed underneath this screen (another Organiser published
     * it, or results came in), and controls for a Draft it no longer is can
     * only be refused again.
     */
    async function rereadRound(): Promise<void> {
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: roundKey(), exact: true }),
            queryClient.invalidateQueries({ queryKey: keys.rounds(toValue(eventSlug)), exact: true }),
        ]);
    }

    return { replaceRound, rereadRound };
}
