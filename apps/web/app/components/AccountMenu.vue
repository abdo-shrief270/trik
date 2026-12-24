<script setup lang="ts">
import { AGENT_DOT, AGENT_STATUSES, type AgentStatus } from '../utils/agentStatus'

/**
 * Who is signed in (W65): the avatar at the bottom of the rail, with the person's status dot. The menu opens
 * upwards: name and email, their status (for someone who answers conversations), profile, language, theme,
 * keyboard shortcuts and sign out.
 */
const session = useSessionStore()
const { t } = useI18n()
const toast = useToast()
const { other, set: setLanguage } = useLanguage()
const shortcuts = useShortcutsSheet()
const { status, available, saving, set } = useAgentStatus()
const current = computed<AgentStatus>(() => status.value ?? 'offline')
async function pick(next: AgentStatus, close: (refocus?: boolean) => void) {
  close()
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
  <UiMenu :label="t('shell.account')" placement="side-up" width="w-72">
    <template #trigger="{ toggle, attrs }">
      <UiTooltip :text="available ? `${t('shell.account')} · ${t(`agentStatus.${current}`)}` : t('shell.account')" side="end" :describe="false">
        <button
          type="button"
          v-bind="attrs"
          class="relative grid size-10 place-items-center rounded-card hit-44 hover:bg-surface-hover"
          :aria-label="available ? t('agentStatus.trigger', { status: t(`agentStatus.${current}`) }) + ' · ' + t('shell.account') : `${session.user?.name ?? t('nav.account')} · ${t('shell.account')}`"
          :data-agent-status="available ? 'rail' : undefined"
          @click="toggle"
        >
          <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="sm" />
          <span v-if="available" class="absolute end-0 bottom-0 grid size-3.5 place-items-center rounded-pill bg-surface-page" aria-hidden="true"><span class="size-2.5 rounded-pill" :class="AGENT_DOT[current]" /></span>
        </button>
      </UiTooltip>
    </template>
    <template #default="{ close }">
      <div class="flex items-center gap-2.5 px-2.5 pt-1.5 pb-2.5">
        <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="md" />
        <div class="min-w-0">
          <p class="truncate font-semibold">{{ session.user?.name }}</p>
          <p class="truncate text-caption text-muted" dir="ltr">{{ session.user?.email }}</p>
        </div>
      </div>
      <template v-if="available">
        <UiMenuDivider />
        <p class="px-2.5 pt-0.5 pb-1 text-caption font-medium text-muted">{{ t('agentStatus.label') }}</p>
        <UiMenuItem v-for="s in AGENT_STATUSES" :key="s" :checked="s === current" :disabled="saving" @click="pick(s, close)">
          <template #icon><span class="size-2 shrink-0 rounded-pill" :class="AGENT_DOT[s]" aria-hidden="true" /></template>
          {{ t(`agentStatus.${s}`) }}<template #hint>{{ t(`agentStatus.hint.${s}`) }}</template>
        </UiMenuItem>
      </template>
      <UiMenuDivider />
      <UiMenuItem icon="user" to="/settings/profile" @click="close(false)">{{ t('shell.profile') }}</UiMenuItem>
      <UiMenuItem icon="lock" to="/settings/security" @click="close(false)">{{ t('settingsNav.security') }}<template v-if="session.user?.two_factor" #end><UiChip tone="ok">{{ t('shell.twoStepOn') }}</UiChip></template></UiMenuItem>
      <UiMenuItem v-if="other" icon="globe" @click="setLanguage(other.code)"><span :lang="other.code">{{ other.name }}</span></UiMenuItem>
      <UiMenuItem icon="keyboard" keys="?" @click="close(); shortcuts = true">{{ t('shortcuts.title') }}</UiMenuItem>
      <div class="flex items-center justify-between gap-3 px-2.5 py-1.5">
        <span class="text-ink">{{ t('ui.theme.label') }}</span>
        <UiThemePicker compact menu />
      </div>
      <UiMenuDivider />
      <UiMenuItem icon="logout" tone="danger" @click="session.signOut()">{{ t('auth.signOut') }}</UiMenuItem>
    </template>
  </UiMenu>
</template>
