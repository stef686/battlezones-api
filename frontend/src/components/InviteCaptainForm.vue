<script setup lang="ts">
/**
 * An Organiser inviting a Captain to enter the Event and register their party:
 * the only way into an Invite-only Event short of being added by hand, and a
 * nudge to particular people on an Open one.
 *
 * Named by address, with a name for an account that does not exist yet. The
 * API refuses a Draft ("Publish the event first."): the form says so up
 * front, and shows the refusal as sent if an address is tried anyway.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { ref } from 'vue';

import { useApiClient } from '@/api';
import { formFailure, type FormFailure } from '@/api/errors';
import { inviteCaptain } from '@/api/events';
import { keys } from '@/api/keys';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import TextField from '@/components/TextField.vue';

const props = defineProps<{
  eventSlug: string;
  /** A Draft takes no Invites yet, which is said before anybody types an address. */
  isDraft: boolean;
}>();

const client = useApiClient();
const queryClient = useQueryClient();

const email = ref('');
const name = ref('');

const sending = ref(false);
const failure = ref<FormFailure | null>(null);

/**
 * Who the last Invite went to, by the account's name or else the address: an
 * address that already has an account keeps its owner's name, not the one
 * typed here.
 */
const sentTo = ref<string | null>(null);

function fieldErrors(field: string): string[] {
  return failure.value?.fields[field] ?? [];
}

async function send(): Promise<void> {
  sending.value = true;
  failure.value = null;
  sentTo.value = null;

  try {
    const invite = await inviteCaptain(client, props.eventSlug, { email: email.value, name: name.value });

    sentTo.value = invite.name ?? invite.email;
  } catch (caught) {
    failure.value = formFailure(caught, 'The invite could not be sent.', ['email', 'name']);

    return;
  } finally {
    sending.value = false;
  }

  email.value = '';
  name.value = '';

  // The new Invite joins those waiting on the hub's list below.
  await queryClient.invalidateQueries({ queryKey: keys.invites(props.eventSlug) });
}
</script>

<template>
  <form
    class="flex flex-col gap-4 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
    novalidate
    data-testid="invite-captain-form"
    @submit.prevent="send"
  >
    <h2 class="text-sm font-medium text-foreground">
      Invite a Captain
    </h2>

    <p
      v-if="isDraft"
      class="text-sm text-muted-foreground-1"
    >
      Invites go out once the event is published.
    </p>

    <TextField
      v-model="email"
      label="Email"
      type="email"
      inputmode="email"
      testid="invite-captain-email"
      hint="They are emailed an invite to enter and register their party."
      :errors="fieldErrors('email')"
    />

    <TextField
      v-model="name"
      label="Name (optional)"
      testid="invite-captain-name"
      :errors="fieldErrors('name')"
    />

    <AppAlert
      v-if="failure?.message"
      data-testid="invite-captain-error"
      tone="error"
    >
      {{ failure.message }}
    </AppAlert>

    <AppAlert
      v-if="sentTo !== null"
      data-testid="invite-captain-sent"
      tone="success"
    >
      Invite sent to {{ sentTo }}.
    </AppAlert>

    <AppButton
      type="submit"
      data-testid="invite-captain"
      :disabled="sending"
      block
    >
      {{ sending ? 'Sending…' : 'Send invite' }}
    </AppButton>
  </form>
</template>
