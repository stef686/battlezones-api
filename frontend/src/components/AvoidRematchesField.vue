<script setup lang="ts">
/**
 * Whether a Random Event pairs without a Rematch while any pairing avoids
 * one. Shown only for Random by its parents: Swiss avoids Rematches by its
 * nature, and a Round Robin or a Knockout cannot make one.
 *
 * Edits a value its parent owns and never writes to the API.
 */
import { useId } from 'vue';

defineProps<{
  testid: string;
  errors?: string[];
}>();

const model = defineModel<boolean>({ required: true });

const id = useId();
const hintId = useId();
</script>

<template>
  <div class="flex flex-col gap-2">
    <div class="flex items-start justify-between gap-4">
      <div>
        <label
          :for="id"
          class="block text-sm font-medium text-foreground"
        >
          Avoid rematches
        </label>
        <p
          :id="hintId"
          class="mt-1 text-sm text-muted-foreground"
        >
          {{ model
            ? 'Nobody meets the same opponent twice while another pairing avoids it.'
            : 'Rounds are paired purely by chance, so players may meet again.' }}
        </p>
      </div>

      <!-- Preline's switch: a real checkbox under the drawn track, so the
           keyboard, the label and a screen reader all reach it. -->
      <span class="relative inline-block h-6 w-11 shrink-0">
        <input
          :id="id"
          type="checkbox"
          role="switch"
          :checked="model"
          :aria-describedby="hintId"
          :data-testid="testid"
          class="peer absolute inset-0 z-10 size-full cursor-pointer opacity-0"
          @change="model = ($event.target as HTMLInputElement).checked"
        >
        <span class="absolute inset-0 rounded-full bg-surface transition-colors duration-200 ease-in-out peer-checked:bg-primary peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-focus-visible:ring-offset-2" />
        <span class="absolute start-0.5 top-1/2 size-5 -translate-y-1/2 rounded-full bg-switch shadow-xs transition-transform duration-200 ease-in-out peer-checked:translate-x-full" />
      </span>
    </div>

    <p
      v-for="message in errors ?? []"
      :key="message"
      class="text-sm text-destructive"
    >
      {{ message }}
    </p>
  </div>
</template>
