<script setup lang="ts">
import { AGENT_DOT, AGENT_STATUSES, type AgentStatus } from '../utils/agentStatus'

/**
 * The person's own status (#86) as three choices side by side: online, away or offline, each with its dot and a
 * line that says what the chosen one means. On the phone More page (on the desktop the account menu at the bottom
 * of the rail holds the same choices). Shown only to someone who answers conversations, once the first heartbeat
 * has answered.
 */
const { t } = useI18n()
const toast = useToast()
const { status, available, saving, set } = useAgentStatus()

const current = computed<AgentStatus>(() => status.value ?? 'offline')
async function pick(next: AgentStatus) {
  if (next === current.value) return
  try {
    await set(next)
    toast.success(t(`agentStatus.set.${next}`))
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
</script>

<template>
  <div v-if="available">
    <div role="radiogroup" :aria-label="t('agentStatus.label')" data-agent-status="list" class="flex gap-0.5 rounded-control bg-surface-sunken p-0.5">
      <button
        v-for="s in AGENT_STATUSES"
        :key="s"
        type="button"
        role="radio"
        :aria-checked="s === current"
        :disabled="saving"
        class="flex min-h-10 min-w-0 flex-1 items-center justify-center gap-2 rounded-chip px-2 font-medium transition-colors duration-fast disabled:opacity-55"
        :class="s === current ? 'bg-surface text-ink shadow-1' : 'text-muted hover:text-ink'"
        @click="pick(s)"
      >
        <span class="size-2 shrink-0 rounded-pill" :class="AGENT_DOT[s]" aria-hidden="true" /><span class="truncate">{{ t(`agentStatus.${s}`) }}</span>
      </button>
    </div>
    <p class="mt-1.5 text-caption text-muted">{{ t(`agentStatus.hint.${current}`) }}</p>
  </div>
</template>
