<script setup lang="ts">
import type { Chain, Slot } from '../utils/flow'

/** A path of the flow, top to bottom; a branch holds its two sides (this component again), side by side from 768 px and one under the other on a phone. */
defineProps<{ chain: Chain; lane?: boolean }>()
const emit = defineEmits<{ add: [slot: Slot] }>()
const { t } = useI18n()
const { flow } = useAutomationEditorContext()
const { stepTitle } = useAutomationText()
const nameOf = (id: string | null) => { const s = flow.value.steps.find((x) => x.id === id); return s ? stepTitle(s) : '' }
</script>

<template>
  <ol class="flex w-full flex-col">
    <li v-for="(n, i) in chain.nodes" :key="n.step.id">
      <FlowAdd :at="n.slot" @add="emit('add', $event)" />
      <div class="mx-auto w-full" :class="lane ? '' : 'md:max-w-md'"><FlowNodeButton :step="n.step" /></div>
      <div v-if="n.lanes" class="grid gap-x-4 max-md:ms-4 max-md:border-s max-md:border-line-strong max-md:ps-3 md:grid-cols-2">
        <section v-for="side in (['then', 'else'] as const)" :key="side" class="flex min-w-0 flex-col pt-3" :aria-label="`${nameOf(n.step.id)}: ${t(side === 'then' ? 'automations.yes' : 'automations.no')}`">
          <UiChip class="self-start md:self-center" :tone="side === 'then' ? 'ok' : 'mute'">{{ t(side === 'then' ? 'automations.yes' : 'automations.no') }}</UiChip>
          <FlowChain :chain="n.lanes[side]" lane @add="emit('add', $event)" />
        </section>
      </div>
      <p v-if="n.lanes && i < chain.nodes.length - 1" class="pt-3 text-center text-caption text-muted">{{ t('automations.join') }}</p>
    </li>
  </ol>
  <template v-if="chain.end">
    <FlowAdd :at="chain.end.slot" last @add="emit('add', $event)" />
    <p class="pt-1.5 text-center text-caption text-muted">{{ chain.end.to ? t('automations.goesOn', { step: nameOf(chain.end.to) }) : t('automations.ends') }}</p>
  </template>
</template>
