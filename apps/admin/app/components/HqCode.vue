<script setup lang="ts">
/** A key, an id or an action name as the system writes it: always left to right, never translated. */
defineProps<{ value: string }>()
</script>

<template>
  <code class="rounded-chip bg-surface-sunken px-1.5 py-px font-mono text-xs break-all text-soft" dir="ltr">{{ value }}</code>
</template>
