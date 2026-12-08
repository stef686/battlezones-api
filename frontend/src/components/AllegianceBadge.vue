<script setup lang="ts">
import { computed } from 'vue';

/**
 * Which side a party fights for, legible at arm's length.
 *
 * Colour and word together: colour alone fails a Player who cannot tell these
 * two hues apart, and the word alone fails everyone scanning a list in a dim
 * hall.
 */
const props = withDefaults(defineProps<{
  allegiance: string | null;
  /**
   * `sm` where it sits in a row with other things that need the width — a
   * Round's listing, where a team's name truncates to make room for it.
   */
  size?: 'sm' | 'md';
}>(), { size: 'md' });

const known = computed(() => props.allegiance === 'loyalist' || props.allegiance === 'traitor');

const label = computed(() => {
  switch (props.allegiance) {
    case 'loyalist':
      return 'Loyalist';
    case 'traitor':
      return 'Traitor';
    default:
      return 'Undeclared';
  }
});

const classes = computed(() => {
  switch (props.allegiance) {
    case 'loyalist':
      return 'bg-loyalist text-loyalist-foreground';
    case 'traitor':
      return 'bg-traitor text-traitor-foreground';
    default:
      return 'border border-border text-muted-foreground-1';
  }
});
</script>

<template>
  <span
    :data-testid="`allegiance-${allegiance ?? 'none'}`"
    :data-known="known"
    :data-size="size"
    class="inline-flex shrink-0 items-center gap-x-1.5 rounded-full text-2xs font-medium uppercase tracking-wide"
    :class="[classes, size === 'sm' ? 'px-1.5 leading-4' : 'px-2.5 py-1']"
  >
    {{ label }}
  </span>
</template>
