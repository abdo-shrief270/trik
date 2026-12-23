<script setup lang="ts">
import type { components } from '~/types/api'
import { AGENT_DOT, AGENT_STATUSES, type AgentStatus } from '~/utils/agentStatus'
import { prefsDraft, type ChannelChoice, type NotificationPreferences } from '../../utils/notificationPrefs'

/** S1: your name, email, language, theme, status and what Trik tells you. */
const { t, locale } = useI18n()
const { languages, set: setLanguage } = useLanguage()
const session = useSessionStore()
const toast = useToast()
const { can } = usePermissions()
const agent = useAgentStatus()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('settingsNav.profile')} · ${t('brand.name')}` })

const you = useSettingsDraft(() => (session.user ? { name: session.user.name ?? '', locale: locale.value as string } : null))
const nameError = ref<string>()
watch(() => you.draft.value?.name, () => { nameError.value = undefined })

// what reaches me; 404 where notifications are not rolled out: the card is not there
const { data: prefs } = useAsyncData(() => `notification-prefs:${session.workspaceId}`, async (): Promise<NotificationPreferences | null> => {
  try { return (await call(useApi().GET('/notifications/preferences', { params: inWorkspace() }))).data } catch { return null }
}, { watch: [() => session.workspaceId] })
const notify = useSettingsDraft<Record<string, ChannelChoice>>(() => (prefs.value ? prefsDraft(prefs.value) : null))

const dirty = computed(() => you.changes.value + notify.changes.value)
function discard() { you.reset(); notify.reset(); nameError.value = undefined }
async function save() {
  const d = you.draft.value
  if (!d) return
  const bad = checkName(d.name)
  if (bad) {
    nameError.value = t(`forms.${bad}`)
    await nextTick()
    focusFirstInvalid()
    return
  }
  await run('save', async () => {
    if (you.changed.value.includes('name')) {
      const res = await call(useApi().PATCH('/auth/me', { body: { name: d.name.trim() } }))
      if (session.user) session.user.name = res.user?.name ?? d.name.trim()
      d.name = session.user?.name ?? d.name
    }
    if (notify.dirty.value) {
      prefs.value = (await call(useApi().PUT('/notifications/preferences', { params: inWorkspace(), body: { events: notify.patch() } }))).data
      notify.commit(prefsDraft(prefs.value))
    }
    // last: the whole page changes language with it
    if (d.locale !== locale.value) await setLanguage(d.locale)
  }, undefined)
  if (!dirty.value) toast.success(t('settingsUi.saved'))
}

// ---- email
const changing = ref(false)
const cancelEmail = () => run('cancel-email', async () => {
  await call(useApi().DELETE('/auth/email/change'))
  if (session.user) session.user.pending_email = null
}, t('settingsUi.profile.emailCancelled'))
const verify = () => run('verify', () => session.resendVerification(), t('verify.sent', { email: session.user?.email ?? '' }))

// ---- your status (saved at once) and how the team sees you
const statuses = computed(() => AGENT_STATUSES.map((s) => ({ value: s, label: t(`agentStatus.${s}`), hint: t(`agentStatus.hint.${s}`) })))
const status = computed({
  get: () => agent.status.value ?? 'offline',
  set: (next: AgentStatus) => void run('status', () => agent.set(next), t(`agentStatus.set.${next}`)),
})
const { nameOf } = useTeams()
const { data: me } = useAsyncData(() => `agent-me:${session.workspaceId}`, async (): Promise<components['schemas']['Agent'] | null> => {
  try { return (await call(useApi().GET('/team/agents/me', { params: inWorkspace() }))).data } catch { return null }
}, { watch: [() => session.workspaceId] })
const role = computed(() => t(`roles.${session.workspace?.role ?? 'agent'}`))
const facts = computed(() => {
  if (!me.value) return []
  const teams = me.value.team_ids.map((id) => nameOf(id)).filter(Boolean)
  return [
    { label: t('settingsUi.profile.open'), value: formatNumber(me.value.open_conversations, locale.value) },
    { label: t('settingsUi.profile.teams'), value: teams.join(' · ') },
    { label: t('settingsUi.profile.shift'), value: t(me.value.on_shift ? 'settingsUi.profile.onShift' : 'settingsUi.profile.offShift') },
    { label: t('settingsUi.profile.capacity'), value: me.value.effective_capacity == null ? t('settingsUi.profile.noLimit') : formatNumber(me.value.effective_capacity, locale.value) },
  ]
})
</script>

<template>
  <SettingsFrame :subtitle="t('settingsUi.profile.sub')" :dirty="dirty" :saving="busy === 'save'" @save="save" @discard="discard">
    <SettingsCard v-if="you.draft.value" :title="t('settingsUi.profile.you')">
      <SettingsRow :label="t('auth.name')" :hint="t('settingsUi.profile.nameHint')">
        <UiInput v-model="you.draft.value.name" :label="t('auth.name')" hide-label autocomplete="name" :maxlength="120" :error="nameError" />
      </SettingsRow>
      <SettingsRow :label="t('auth.email')">
        <template #hint>
          {{ t('settingsUi.profile.emailHint') }}
          <button type="button" class="relative text-indigo hit-44 hover:underline" @click="changing = true">{{ t('settingsUi.profile.changeEmail') }}</button>
        </template>
        <span class="flex min-w-0 flex-wrap items-center gap-2 md:justify-end">
          <bdi class="min-w-0 font-medium break-all" dir="ltr">{{ session.user?.email }}</bdi>
          <UiChip :tone="session.user?.email_verified ? 'ok' : 'warn'">{{ t(session.user?.email_verified ? 'settings.verified' : 'settings.notVerified') }}</UiChip>
          <UiButton v-if="!session.user?.email_verified" size="sm" variant="secondary" :loading="busy === 'verify'" @click="verify">{{ t('verify.resend') }}</UiButton>
        </span>
      </SettingsRow>
      <div v-if="session.user?.pending_email" class="px-4 py-3">
        <UiAlert tone="info">
          <i18n-t keypath="settingsUi.profile.emailPending" scope="global"><template #email><bdi class="font-medium break-all" dir="ltr">{{ session.user.pending_email }}</bdi></template></i18n-t>
          <template #action><UiButton size="sm" variant="secondary" :loading="busy === 'cancel-email'" @click="cancelEmail">{{ t('settingsUi.profile.emailCancel') }}</UiButton></template>
        </UiAlert>
      </div>
      <SettingsRow :label="t('settingsUi.profile.role')" :hint="t('settingsUi.profile.roleHint')">
        <span class="flex min-w-0 items-center gap-2 md:justify-end"><bdi class="truncate">{{ session.workspace?.name }}</bdi><UiChip>{{ role }}</UiChip></span>
      </SettingsRow>
    </SettingsCard>

    <SettingsCard v-if="you.draft.value" :title="t('settingsUi.profile.look')" :description="t('language.hint')">
      <SettingsRow :label="t('settings.languageLabel')">
        <template v-if="you.changed.value.includes('locale')" #label-end><UiChip tone="info">{{ t('settingsUi.changed') }}</UiChip></template>
        <UiSegmented v-model="you.draft.value.locale" :label="t('settings.languageLabel')" :options="languages" class="max-md:[&>*]:flex-1" />
      </SettingsRow>
      <SettingsRow :label="t('settingsUi.profile.theme')" :hint="t('settingsUi.profile.themeHint')" auto><UiThemePicker /></SettingsRow>
    </SettingsCard>

    <SettingsCard v-if="agent.available.value" :title="t('agentStatus.label')" :description="t('settingsUi.profile.statusSub')" padded>
      <template #actions>{{ t('settingsUi.savedAtOnce') }}</template>
      <SettingsChoice v-model="status" :label="t('agentStatus.label')" :options="statuses" columns :disabled="agent.saving.value">
        <template #option="{ option }"><span class="size-2 shrink-0 rounded-pill" :class="AGENT_DOT[option.value]" aria-hidden="true" /></template>
      </SettingsChoice>
    </SettingsCard>

    <NotificationPrefs v-if="prefs && notify.draft.value" v-model="notify.draft.value" :prefs="prefs" />

    <EmailChangeModal v-model="changing" />

    <template v-if="me" #aside>
      <SettingsCard :title="t('settingsUi.profile.seen')" padded>
        <div class="mb-3 flex items-center gap-2.5">
          <UiAvatar :id="session.user?.id" :name="session.user?.name ?? ''" />
          <div class="min-w-0">
            <p class="truncate font-medium"><bdi>{{ session.user?.name }}</bdi></p>
            <p class="text-caption text-muted">{{ role }}<template v-if="agent.available.value"> · {{ t(`agentStatus.${status}`) }}</template></p>
          </div>
        </div>
        <SettingsFacts :facts="facts" />
      </SettingsCard>
      <SettingsNotes v-if="can('inbox.conversations.reply')" :title="t('agentStatus.label')" :items="AGENT_STATUSES.map((s) => `${t(`agentStatus.${s}`)}: ${t(`agentStatus.hint.${s}`)}`)" :href="helpUrl('agent-status', locale)" />
    </template>
  </SettingsFrame>
</template>
