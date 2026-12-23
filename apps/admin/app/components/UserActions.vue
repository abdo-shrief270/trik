<script setup lang="ts">
/** The account actions as rows: what it is, what it does, a chevron (H6, H7). */
defineProps<{ actions: UserAction[] }>()
const emit = defineEmits<{ act: [action: UserAction] }>()
const { t } = useI18n()
const danger = (a: UserAction) => a === 'suspend' || a === 'reset-two-factor'
</script>

<template>
  <ul class="divide-y divide-line-soft">
    <li v-for="a in actions" :key="a">
      <button type="button" class="flex min-h-11 w-full items-center gap-2 rounded-control py-2 text-start hover:bg-surface-hover" @click="emit('act', a)">
        <span class="min-w-0 flex-1"><span class="block font-medium" :class="danger(a) ? 'text-danger' : ''">{{ t(`actions.user.${a}`) }}</span><span class="block text-caption text-muted">{{ t(`actions.user.${a}Short`) }}</span></span>
        <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
      </button>
    </li>
  </ul>
</template>
