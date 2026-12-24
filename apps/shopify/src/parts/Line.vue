<script setup lang="ts">
// One line of a card: what it is (and a note under it) at the start, its state or control at the end.
defineProps<{ label: string; note?: string }>()
</script>

<template>
  <s-grid gridTemplateColumns="1fr auto" gap="base" alignItems="center" paddingBlock="small-300">
    <s-stack gap="none">
      <s-text>{{ label }}</s-text>
      <s-text v-if="note || $slots.note" color="subdued"><slot name="note">{{ note }}</slot></s-text>
    </s-stack>
    <slot />
  </s-grid>
</template>
