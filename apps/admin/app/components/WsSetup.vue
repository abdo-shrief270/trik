<script setup lang="ts">
import type { components } from '~/types/api'

/** The setup steps of a workspace: which are done. */
const props = defineProps<{ ws: components['schemas']['AdminWorkspace'] }>()
const { t } = useI18n()
const { num } = useWhen()
const steps = computed(() => (['email', 'whatsapp', 'store', 'confirmation', 'team'] as const).map((k) => ({ key: k, done: props.ws.checklist[k] })))
const done = computed(() => steps.value.filter((s) => s.done).length)
</script>

<template>
  <HqCard :title="t('workspace.checklist')">
    <template #end><UiChip :tone="done === steps.length ? 'ok' : 'mute'">{{ t('workspace.stepsDone', { n: num(done), of: num(steps.length) }) }}</UiChip></template>
    <ul class="flex flex-col gap-2">
      <li v-for="s in steps" :key="s.key" class="flex items-center gap-2" :class="s.done ? '' : 'text-muted'">
        <UiIcon :name="s.done ? 'check' : 'minus'" :size="14" class="shrink-0" :class="s.done ? 'text-success' : ''" />{{ t(`workspace.steps.${s.key}`) }}<span class="sr-only">{{ s.done ? t('workspace.done') : t('workspace.todo') }}</span>
      </li>
    </ul>
  </HqCard>
</template>
