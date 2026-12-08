<script setup lang="ts">
/**
 * What an Organiser does with a Draft Round, under its header on the Round
 * screen: read what it holds, pair it again or swap opponents if it is wrong,
 * then publish it.
 *
 * It lives on the screen Players see rather than on one of its own, so what
 * an Organiser publishes is exactly what they reviewed.
 *
 * Publishing tells every Player in the Round, so it is asked first even
 * though it can be undone. The Organiser stays where they are afterwards; the
 * Round, the list of Rounds and the Event are all read again, because
 * publishing the first Round may be what starts the Event.
 *
 * Pairing again replaces the Games with a fresh Pairing of the field as it
 * stands, keeping the Round's number and place. A Draft Round is always the
 * latest, so it is always offered; anything the API refuses leaves the shown
 * Pairing as it was.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { computed, ref, watch } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { keys } from '@/api/keys';
import { publishRound, regenerateRound, roundTitle, type RoundDetail } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { useDraftRoundWrites } from '@/composables/useDraftRoundWrites';

const props = defineProps<{
  eventSlug: string;
  round: RoundDetail;
  /** Whether its Games may be recombined: never in a Round Robin, which follows its schedule. */
  swappable: boolean;
  /**
   * A swap on its way. Publishing or pairing again meanwhile would race it,
   * and whichever answer landed last would be what the screen showed.
   */
  swapSending: boolean;
}>();

/** Whether a tap on a Game picks it for a swap. The Round screen owns the picking. */
const swapping = defineModel<boolean>('swapping', { required: true });

const client = useApiClient();
const queryClient = useQueryClient();
const { replaceRound, rereadRound } = useDraftRoundWrites(() => props.eventSlug);

const confirming = ref(false);
const publishing = ref(false);
const confirmingRepair = ref(false);
const repairing = ref(false);
/** Said once the new Pairing is on screen, since it replaces the old in place. */
const repaired = ref(false);
const problem = ref<string | null>(null);

/**
 * A publish or a pairing again on its way, which the Round screen holds the
 * swap picking for, as this holds its own buttons for a swap.
 */
const writing = defineModel<boolean>('writing', { default: false });

/** One request at a time: publishing a Pairing being replaced would race it. */
const busy = computed(() => publishing.value || repairing.value || props.swapSending);

watch(() => publishing.value || repairing.value, (inFlight) => {
  writing.value = inFlight;
});

const title = computed(() => roundTitle(props.round));

/**
 * "12 games · 1 bye · 2 rematches". Rematches only where there are some: the
 * API flags them only in a format where meeting again is a problem, and a
 * "0 rematches" there would read as a check that was never made elsewhere.
 */
const summary = computed(() => {
  const games = props.round.games.filter((game) => !game.is_bye).length;
  const byes = props.round.games.length - games;
  const rematches = props.round.games.filter((game) => game.is_rematch === true).length;

  const parts = [counted(games, 'game'), counted(byes, 'bye')];

  if (rematches > 0) {
    parts.push(counted(rematches, 'rematch', 'rematches'));
  }

  return parts.join(' · ');
});

function counted(count: number, one: string, many = `${one}s`): string {
  return `${count} ${count === 1 ? one : many}`;
}

async function publish(): Promise<void> {
  publishing.value = true;
  problem.value = null;
  repaired.value = false;

  const roundId = props.round.id;

  try {
    const published = await publishRound(client, props.eventSlug, roundId);

    await replaceRound(roundId, published);
    await Promise.all([
      // Exact: the publish answered with this Round, and no other changed.
      queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug), exact: true }),
      queryClient.invalidateQueries({ queryKey: keys.event(props.eventSlug), exact: true }),
      // An Organiser who also plays now has a Game to be told about. The
      // pulse needs no nudge: it starts once the Event reads as active.
      queryClient.invalidateQueries({ queryKey: keys.myGame(props.eventSlug) }),
    ]);
  } catch (caught) {
    await refused(roundId, caught, 'The round could not be published.');
  } finally {
    publishing.value = false;
  }
}

async function pairAgain(): Promise<void> {
  repairing.value = true;
  problem.value = null;
  repaired.value = false;

  const roundId = props.round.id;

  try {
    const paired = await regenerateRound(client, props.eventSlug, roundId);

    // The Round keeps its id, number and status, so nothing but its own
    // detail changed and the list of Rounds is left as it is.
    await replaceRound(roundId, paired);
    repaired.value = true;
  } catch (caught) {
    await refused(roundId, caught, 'The round could not be paired again.');
  } finally {
    repairing.value = false;
  }
}

async function refused(roundId: number, caught: unknown, fallback: string): Promise<void> {
  problem.value = caught instanceof ApiError ? caught.message : fallback;

  await rereadRound(roundId);
}
</script>

<template>
  <section
    data-testid="draft-actions"
    aria-label="Review this round"
    class="flex flex-col gap-3"
  >
    <p
      data-testid="draft-summary"
      class="text-center text-sm text-muted-foreground-1"
    >
      {{ summary }}
    </p>

    <!-- Full width and thumb height: an Organiser publishes standing in a
         hall with a phone in one hand. -->
    <AppButton
      data-testid="publish-round"
      :disabled="busy"
      block
      @click="confirming = true"
    >
      {{ publishing ? 'Publishing…' : `Publish ${title}` }}
    </AppButton>

    <AppButton
      data-testid="pair-again"
      variant="secondary"
      :disabled="busy"
      block
      @click="confirmingRepair = true"
    >
      {{ repairing ? 'Pairing…' : 'Pair again' }}
    </AppButton>

    <AppButton
      v-if="swappable"
      data-testid="swap-opponents"
      variant="secondary"
      :aria-pressed="swapping"
      :disabled="busy"
      block
      @click="swapping = !swapping"
    >
      {{ swapping ? 'Done swapping' : 'Swap opponents' }}
    </AppButton>

    <AppAlert
      v-if="repaired"
      data-testid="paired-again"
      tone="success"
    >
      Paired again
    </AppAlert>

    <AppAlert
      v-if="problem !== null"
      data-testid="draft-actions-problem"
      tone="error"
    >
      {{ problem }}
    </AppAlert>

    <ConfirmDialog
      v-model:open="confirming"
      :title="`Publish ${title}?`"
      confirm-label="Publish"
      confirm-variant="primary"
      testid="publish-round-confirm"
      @confirm="publish"
    >
      Players see their pairings and are told now.
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="confirmingRepair"
      :title="`Pair ${title} again?`"
      confirm-label="Pair again"
      testid="pair-again-confirm"
      @confirm="pairAgain"
    >
      Any swaps you've made will be lost.
    </ConfirmDialog>
  </section>
</template>
