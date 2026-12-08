<script setup lang="ts">
/**
 * A labelled on/off switch, with a line under the label saying what it does.
 *
 * Preline's switch: a real checkbox under the drawn track, so the keyboard,
 * the label and a screen reader all reach it. Every switch in the app is this
 * one, so the track is drawn in one place.
 */
import { useId } from 'vue';

withDefaults(defineProps<{
  label: string;
  /** What switching it does, where the label alone does not say. */
  hint?: string;
  testid: string;
  disabled?: boolean;
  errors?: string[];
}>(), {
  hint: undefined,
  disabled: false,
  errors: () => [],
});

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
          {{ label }}
        </label>
        <p
          v-if="hint !== undefined"
          :id="hintId"
          class="mt-1 text-sm text-muted-foreground"
        >
          {{ hint }}
        </p>
      </div>

      <span class="relative inline-block h-6 w-11 shrink-0">
        <input
          :id="id"
          type="checkbox"
          role="switch"
          :checked="model"
          :disabled="disabled"
          :aria-describedby="hint === undefined ? undefined : hintId"
          :data-testid="testid"
          class="peer absolute inset-0 z-10 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
          @change="model = ($event.target as HTMLInputElement).checked"
        >
        <span class="absolute inset-0 rounded-full bg-surface transition-colors duration-200 ease-in-out peer-disabled:opacity-50 peer-checked:bg-primary peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-focus-visible:ring-offset-2" />
        <span class="absolute start-0.5 top-1/2 size-5 -translate-y-1/2 rounded-full bg-switch shadow-xs transition-transform duration-200 ease-in-out peer-checked:translate-x-full" />
      </span>
    </div>

    <p
      v-for="message in errors"
      :key="message"
      class="text-sm text-destructive"
    >
      {{ message }}
    </p>
  </div>
</template>
