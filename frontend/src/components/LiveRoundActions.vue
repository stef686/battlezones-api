<script setup lang="ts">
/**
 * Taking a Live Round back to Draft, for an Organiser who published it too
 * soon or with the wrong Pairing.
 *
 * The Round screen offers this only where it could work: nobody has played
 * on the Round yet, and on a Round Robin it is the latest Live Round, since
 * they come down from the latest back. The API still decides, and says why
 * when it will not.
 *
 * Players stop seeing the pairings, so it is asked first. The Organiser stays
 * on the Round, which comes back as a Draft with the Draft's controls.
 *
 * A refusal is handed to the Round screen (`v-model:problem`) rather than
 * kept here: the commonest one — a result came in meanwhile — is exactly the
 * one that, once the Round is read again, takes this button away, and the
 * reason would go with it.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { keys } from '@/api/keys';
import { roundTitle, unpublishRound, type RoundDetail } from '@/api/rounds';
import AppButton from '@/components/AppButton.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { useDraftRoundWrites } from '@/composables/useDraftRoundWrites';

const props = defineProps<{
  eventSlug: string;
  round: RoundDetail;
}>();

const client = useApiClient();
const queryClient = useQueryClient();
const { replaceRound, rereadRound } = useDraftRoundWrites(() => props.eventSlug);

const confirming = ref(false);
const unpublishing = ref(false);
const problem = defineModel<string | null>('problem', { required: true });

const title = computed(() => roundTitle(props.round));

async function unpublish(): Promise<void> {
  unpublishing.value = true;
  problem.value = null;

  const roundId = props.round.id;

  try {
    await replaceRound(roundId, await unpublishRound(client, props.eventSlug, roundId));
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug), exact: true }),
      queryClient.invalidateQueries({ queryKey: keys.event(props.eventSlug), exact: true }),
      // A Player's Game in it is gone from their screen with it.
      queryClient.invalidateQueries({ queryKey: keys.myGame(props.eventSlug) }),
    ]);
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'The round could not be unpublished.';
    await rereadRound(roundId);
  } finally {
    unpublishing.value = false;
  }
}
</script>

<template>
  <section
    data-testid="live-actions"
    aria-label="Take this round back"
    class="flex flex-col gap-3"
  >
    <AppButton
      data-testid="unpublish-round"
      variant="secondary"
      :disabled="unpublishing"
      block
      @click="confirming = true"
    >
      {{ unpublishing ? 'Unpublishing…' : 'Unpublish' }}
    </AppButton>

    <ConfirmDialog
      v-model:open="confirming"
      :title="`Unpublish ${title}?`"
      confirm-label="Unpublish"
      testid="unpublish-round-confirm"
      @confirm="unpublish"
    >
      Players stop seeing these pairings until you publish again.
    </ConfirmDialog>
  </section>
</template>
