<script setup lang="ts">
import type { components } from '~/types/api'

/** The shop's setup steps at a glance: the Start tab's list (the seller's own home page), without the details. */
const props = defineProps<{ ws: components['schemas']['AdminWorkspace'] }>()
const emit = defineEmits<{ go: [tab: 'start'] }>()
const { t } = useI18n()
const { num } = useWhen()
const { start, failed, load, items } = useShopStart(() => props.ws.id)
onMounted(load)
const steps = computed(() => items((start.value?.steps ?? []).filter((s) => s.state !== 'off'), true))
const done = computed(() => steps.value.filter((s) => s.state === 'done').length)
</script>

<template>
  <HqCard :title="t('workspace.checklist')">
    <template #end>
      <UiChip v-if="start" :tone="done === steps.length ? 'ok' : 'mute'">{{ t('workspace.stepsDone', { n: num(done), of: num(steps.length) }) }}</UiChip>
      <button type="button" class="text-caption font-medium text-indigo hover:underline" @click="emit('go', 'start')">{{ t('workspace.tabs.start') }}</button>
    </template>
    <p v-if="failed && !start" class="text-muted">{{ t('start.failed') }}</p>
    <div v-else-if="!start" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="lines" :rows="4" /></div>
    <ul v-else class="flex flex-col gap-2">
      <li v-for="s in steps" :key="s.id" class="flex items-center gap-2" :class="s.state === 'done' ? '' : 'text-muted'">
        <UiIcon :name="s.state === 'done' ? 'check' : s.state === 'pending' ? 'clock' : 'minus'" :size="14" class="shrink-0" :class="s.state === 'done' ? 'text-success' : ''" />{{ s.title }}<span class="sr-only">{{ s.state === 'done' ? t('workspace.done') : t('workspace.todo') }}</span>
      </li>
    </ul>
  </HqCard>
</template>
