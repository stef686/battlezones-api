<script setup lang="ts">
/**
 * Publishing a Round Robin's whole schedule at once, so Players see every
 * game ahead of them instead of one Round at a time.
 *
 * Offered once Round 1 is paired and while any Round is left to publish: a
 * Draft, or Rounds the schedule has not reached yet. The API pairs the rest
 * from the schedule without waiting on results, and tells each Round's
 * Players when it comes up. It still refuses where publishing the latest
 * Round alone would, and says why, which is shown as it comes.
 *
 * The card stays after publishing to say it worked, though there is then
 * nothing left to offer.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { keys } from '@/api/keys';
import { publishAllRounds, type RoundSummary } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';

const props = defineProps<{
  eventSlug: string;
  rounds: RoundSummary[];
  /** How many Rounds the Event will run, as the API plans it. */
  roundCount: number | null;
}>();

const client = useApiClient();
const queryClient = useQueryClient();

const confirming = ref(false);
const publishing = ref(false);
const published = ref(false);
const problem = ref<string | null>(null);

const offered = computed(() => props.rounds.length > 0 && (
  props.rounds.some((round) => round.status === 'draft')
  || (props.roundCount !== null && props.rounds.length < props.roundCount)
));

async function publish(): Promise<void> {
  publishing.value = true;
  problem.value = null;

  try {
    await publishAllRounds(client, props.eventSlug);
    published.value = true;
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'The rounds could not be published.';
  } finally {
    publishing.value = false;
  }

  await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
}
</script>

<template>
  <section
    v-if="offered || published"
    data-testid="publish-all-card"
    class="flex flex-col gap-4 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
  >
    <div class="flex flex-col gap-1">
      <h2 class="text-base font-semibold text-foreground">
        Publish every round
      </h2>
      <p class="text-sm text-muted-foreground-1">
        Players see all their games ahead, not one round at a time. Each round's players are told when it comes up.
      </p>
    </div>

    <AppAlert
      v-if="published"
      data-testid="publish-all-done"
      tone="success"
    >
      Every round is published.
    </AppAlert>

    <AppButton
      v-else
      data-testid="publish-all-button"
      variant="secondary"
      :disabled="publishing"
      block
      @click="confirming = true"
    >
      {{ publishing ? 'Publishing…' : 'Publish all rounds' }}
    </AppButton>

    <AppAlert
      v-if="problem !== null"
      data-testid="publish-all-problem"
      tone="error"
    >
      {{ problem }}
    </AppAlert>

    <ConfirmDialog
      v-model:open="confirming"
      title="Publish every round?"
      confirm-label="Publish all"
      confirm-variant="primary"
      testid="publish-all-confirm"
      @confirm="publish"
    >
      Every round left is paired from the schedule and shown to players now. You can only unpublish them again from the latest back.
    </ConfirmDialog>
  </section>
</template>
