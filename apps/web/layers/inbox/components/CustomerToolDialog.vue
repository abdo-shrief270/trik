<script setup lang="ts">
/**
 * The frame of the customer dialogs (block, flag, merge): a `UiModal` from `md`, a bottom `UiSheet` on a phone
 * (the `Ph…` drawings), with the same title, body and footer. `:dismissible="false"` while saving.
 *
 *   <CustomerToolDialog v-model="open" :title="…"> … <template #footer>…</template></CustomerToolDialog>
 */
withDefaults(defineProps<{ title: string; size?: 'sm' | 'md' | 'lg'; dismissible?: boolean }>(), { size: 'md', dismissible: true })
const open = defineModel<boolean>({ default: false })
const wide = useBreakpoint('md')
</script>

<template>
  <UiModal v-if="wide" v-model="open" :title="title" :size="size" :dismissible="dismissible">
    <slot />
    <template v-if="$slots.footer" #footer><slot name="footer" /></template>
  </UiModal>
  <UiSheet v-else v-model="open" :title="title" :dismissible="dismissible">
    <slot />
    <template v-if="$slots.footer" #footer><slot name="footer" /></template>
  </UiSheet>
</template>
