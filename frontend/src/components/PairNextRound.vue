<script setup lang="ts">
/**
 * Pairing the next Round, from the organise hub.
 *
 * Offered only where it could work: the Event is published or under way,
 * no Round is waiting to be published, and the Event has Rounds left to run. Everything else that can stop a Round being paired — results
 * still out, too few Attendees, an Allegiance missing — is the API's to say,
 * and it is shown as said rather than guessed at here.
 *
 * Nothing is asked first: the Round it makes is a Draft, which no Player can
 * see, and the Organiser is taken straight to it to review it.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { type EventSummary, organiserMayChange } from '@/api/events';
import { keys } from '@/api/keys';
import { generateRound, type RoundSummary } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';

const props = defineProps<{
  event: EventSummary;
  rounds: RoundSummary[];
}>();

const client = useApiClient();
const queryClient = useQueryClient();
const router = useRouter();

const pairing = ref(false);
const problem = ref<string | null>(null);

const nextNumber = computed(() => Math.max(0, ...props.rounds.map((round) => round.number)) + 1);

const offered = computed(() => {
  const roundCount = props.event.round_count ?? null;

  // Published or under way: a Draft Event is not yet paired, and a
  // Completed one is over whatever its round count says.
  return organiserMayChange(props.event)
    && (props.event.status === 'published' || props.event.status === 'active')
    && !props.rounds.some((round) => round.status === 'draft')
    && (roundCount === null || props.rounds.length < roundCount);
});

async function pair(): Promise<void> {
  pairing.value = true;
  problem.value = null;

  try {
    const round = await generateRound(client, props.event.slug);

    queryClient.setQueryData(keys.round(props.event.slug, round.id), round);
    await queryClient.invalidateQueries({ queryKey: keys.rounds(props.event.slug), exact: true });
    await router.push({ name: 'round', params: { eventSlug: props.event.slug, roundId: round.id } });
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'The round could not be paired.';
  } finally {
    pairing.value = false;
  }
}
</script>

<template>
  <div
    v-if="offered"
    class="flex flex-col gap-3"
  >
    <AppButton
      data-testid="pair-next-round"
      :disabled="pairing"
      block
      @click="pair"
    >
      {{ pairing ? 'Pairing…' : `Pair Round ${nextNumber}` }}
    </AppButton>

    <AppAlert
      v-if="problem !== null"
      data-testid="pair-next-round-problem"
      tone="error"
    >
      {{ problem }}
    </AppAlert>
  </div>
</template>
