<script setup lang="ts">
import { AGENT_DOT, AGENT_STATUSES, type AgentStatus } from '../utils/agentStatus'

/**
 * The person's own status (#86): online, away or offline, with a dot. `rail`: an entry of the desktop rail that
 * opens a menu; `list`: the three choices as rows (the phone "More" sheet). Shown only to someone who answers
 * conversations, once the first heartbeat has answered.
 */
const props = withDefaults(defineProps<{ variant?: 'rail' | 'list'; wide?: boolean }>(), { variant: 'rail', wide: false })
const { t } = useI18n()
const toast = useToast()
const { status, available, saving, set } = useAgentStatus()

const current = computed<AgentStatus>(() => status.value ?? 'offline')
async function pick(next: AgentStatus, close?: (refocus?: boolean) => void) {
  close?.()
  if (next === current.value) return
  try {
    await set(next)
    toast.success(t(`agentStatus.set.${next}`))
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
const row = 'flex w-full items-start gap-3 rounded-control px-3 py-2 text-start hover:bg-paper focus:bg-paper focus:outline-none'
</script>

<template>
  <template v-if="available">
    <div v-if="props.variant === 'list'" role="radiogroup" :aria-label="t('agentStatus.label')" data-agent-status="list">
      <button v-for="s in AGENT_STATUSES" :key="s" type="button" role="radio" :aria-checked="s === current" :disabled="saving" :class="row" class="min-h-12" @click="pick(s)">
        <span class="mt-1.5 size-3 shrink-0 rounded-chip" :class="AGENT_DOT[s]" aria-hidden="true" />
        <span class="min-w-0 flex-1">
          <span class="block" :class="s === current ? 'font-semibold' : ''">{{ t(`agentStatus.${s}`) }}</span>
          <span class="block text-caption text-muted">{{ t(`agentStatus.hint.${s}`) }}</span>
        </span>
        <UiIcon v-if="s === current" name="check" :size="18" class="mt-1 text-indigo" />
      </button>
    </div>

    <UiMenu v-else :label="t('agentStatus.label')" placement="side-up" width="w-72">
      <template #trigger="{ toggle, attrs }">
        <AppRailItem v-bind="attrs" :label="t(`agentStatus.${current}`)" :wide="props.wide" :aria-label="t('agentStatus.trigger', { status: t(`agentStatus.${current}`) })" data-agent-status="rail" @click="toggle">
          <!-- the dot sits on a white disc: the status colours are made for light surfaces, and the rail is dark -->
          <span class="grid size-[22px] place-items-center rounded-chip bg-white"><span class="size-3 rounded-chip" :class="AGENT_DOT[current]" /></span>
        </AppRailItem>
      </template>
      <template #default="{ close }">
        <p class="px-3 pt-2 pb-1 text-caption font-semibold text-muted">{{ t('agentStatus.label') }}</p>
        <button v-for="s in AGENT_STATUSES" :key="s" type="button" role="menuitem" :aria-current="s === current ? 'true' : undefined" :disabled="saving" :class="row" class="min-h-11" @click="pick(s, close)">
          <span class="mt-1.5 size-3 shrink-0 rounded-chip" :class="AGENT_DOT[s]" aria-hidden="true" />
          <span class="min-w-0 flex-1">
            <span class="block" :class="s === current ? 'font-semibold' : ''">{{ t(`agentStatus.${s}`) }}</span>
            <span class="block text-caption text-muted">{{ t(`agentStatus.hint.${s}`) }}</span>
          </span>
          <UiIcon v-if="s === current" name="check" :size="18" class="mt-1 text-indigo" />
        </button>
      </template>
    </UiMenu>
  </template>
</template>
