<script setup lang="ts">
/**
 * Who may enter the Event: anyone, or only those holding an Invite.
 *
 * The choice governs entry from now on, never who is already in, so where it
 * is moving to Invite only over an entered field the Organiser is told that
 * nobody loses their place.
 */
import { useId } from 'vue';

import type { RegistrationMode } from '@/api/events';
import { REGISTRATION_MODES } from '@/lib/event-fields';

defineProps<{
  /** Whether to say that everyone already entered keeps their place. */
  keepsEntries?: boolean;
  errors?: string[];
}>();

const model = defineModel<RegistrationMode>({ required: true });

const name = useId();
</script>

<template>
  <fieldset>
    <legend class="mb-2 block text-sm font-medium text-foreground">
      Entry
    </legend>

    <div class="flex flex-col gap-2">
      <label
        v-for="mode in REGISTRATION_MODES"
        :key="mode.value"
        class="flex cursor-pointer items-center gap-3 rounded-lg border border-card-line bg-card px-4 py-3 text-sm text-foreground"
      >
        <input
          v-model="model"
          type="radio"
          :name="name"
          :value="mode.value"
          :data-testid="`settings-registration-mode-${mode.value}`"
          class="size-4 shrink-0 border-border bg-background-2 text-primary focus:ring-primary"
        >
        <span>{{ mode.label }} <span class="text-muted-foreground-1">— {{ mode.detail }}</span></span>
      </label>
    </div>

    <p
      v-if="keepsEntries"
      data-testid="settings-registration-mode-keeps-entries"
      class="mt-2 text-sm text-muted-foreground-1"
    >
      Everyone already entered keeps their place.
    </p>

    <p
      v-for="message in errors"
      :key="message"
      class="mt-2 text-sm text-destructive"
    >
      {{ message }}
    </p>
  </fieldset>
</template>
