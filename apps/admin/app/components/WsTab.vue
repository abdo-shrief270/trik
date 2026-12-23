<script setup lang="ts">
/**
 * One tab of a workspace's page: an optional filter `bar`, the content, and at the end either `side` (cards that belong
 * to the tab: a column from 1200 px, under the content below that) or `panel` (the details of a picked row: a drawer or
 * a sheet when there is no room, `v-model:open`).
 */
const open = defineModel<boolean>('open', { default: false })
defineProps<{ panelLabel?: string }>()
const desk = useDesk()
</script>

<template>
  <div class="flex min-h-0 min-w-0 flex-1 flex-col">
    <slot name="bar" />
    <UiFrame v-model:aside-open="open" :aside-label="panelLabel">
      <div class="flex flex-col gap-4 px-gutter py-5 max-md:py-4">
        <slot />
        <slot v-if="!desk" name="side" />
      </div>
      <template v-if="$slots.panel || (desk && $slots.side)" #aside>
        <slot v-if="$slots.panel" name="panel" />
        <div v-else class="flex flex-col gap-3 p-3.5"><slot name="side" /></div>
      </template>
    </UiFrame>
  </div>
</template>
