<script setup lang="ts">
/**
 * The Captains an Organiser has invited who have not entered yet, each with
 * when it last went out and whether it has expired, and a way to send it
 * again. Sending again goes through the same path as inviting, which renews
 * the one Invite in place: a fresh credential, a new expiry, a new email.
 *
 * A Captain who has entered drops off the list: they are an Attendee now.
 * Nothing is drawn while nobody is waiting.
 *
 * A revoked Invite is shown like a live one on purpose. The Invite is the
 * right to enter, and that outlives revocation; what is revoked is its link,
 * which happens when its holder claims an account and logs in as themselves.
 */
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchOutstandingInvites, inviteCaptain, type SentInvite } from '@/api/events';
import { keys } from '@/api/keys';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { dayAndTimeIn } from '@/lib/dates';

const props = defineProps<{
  eventSlug: string;
  /** The Event's own clock, which every time on its screens is read in. */
  timeZone: string;
}>();

const client = useApiClient();
const queryClient = useQueryClient();

const { data: invites } = useQuery({
  queryKey: computed(() => keys.invites(props.eventSlug)),
  queryFn: () => fetchOutstandingInvites(client, props.eventSlug),
  retry: false,
});

const waiting = computed(() => invites.value ?? []);

const sending = ref<number | null>(null);
const resentTo = ref<string | null>(null);
const failure = ref<string | null>(null);

function nameOf(invite: SentInvite): string {
  return invite.name ?? invite.email;
}

/** Only the address is sent: an account keeps the name its owner gave. */
async function sendAgain(invite: SentInvite): Promise<void> {
  sending.value = invite.id;
  resentTo.value = null;
  failure.value = null;

  try {
    const sent = await inviteCaptain(client, props.eventSlug, { email: invite.email });

    resentTo.value = nameOf(sent);
  } catch (caught) {
    failure.value = caught instanceof ApiError ? caught.message : 'The invite could not be sent again.';
  } finally {
    sending.value = null;
  }

  await queryClient.invalidateQueries({ queryKey: keys.invites(props.eventSlug) });
}
</script>

<template>
  <section
    v-if="waiting.length > 0"
    data-testid="outstanding-invites"
    class="flex flex-col gap-3"
  >
    <h2 class="text-sm font-medium text-foreground">
      Invited, not entered yet
    </h2>

    <AppAlert
      v-if="resentTo !== null"
      data-testid="outstanding-invite-resent"
      tone="success"
    >
      Invite sent again to {{ resentTo }}.
    </AppAlert>

    <AppAlert
      v-if="failure !== null"
      tone="error"
    >
      {{ failure }}
    </AppAlert>

    <ul class="-mx-5 divide-y divide-card-divider border-y border-card-divider">
      <li
        v-for="invite in waiting"
        :key="invite.id"
        :data-testid="`outstanding-invite-${invite.id}`"
        class="flex items-center gap-3 px-5 py-3"
      >
        <div class="flex min-w-0 flex-1 flex-col">
          <span class="truncate text-sm text-foreground">{{ nameOf(invite) }}</span>
          <span
            v-if="invite.sent_at"
            class="text-xs text-muted-foreground-1"
          >
            Sent {{ dayAndTimeIn(invite.sent_at, timeZone) }}
          </span>
        </div>

        <StatusBadge
          v-if="invite.has_expired"
          size="sm"
          :data-testid="`outstanding-invite-expired-${invite.id}`"
        >
          Expired
        </StatusBadge>

        <AppButton
          variant="secondary"
          size="sm"
          :data-testid="`outstanding-invite-resend-${invite.id}`"
          :disabled="sending !== null"
          @click="sendAgain(invite)"
        >
          {{ sending === invite.id ? 'Sending…' : 'Send again' }}
        </AppButton>
      </li>
    </ul>
  </section>
</template>
