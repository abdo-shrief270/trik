<script setup lang="ts">
import type { SettingsColumn } from '../../../utils/phoneTable'
import type { components } from '~/types/api'

/** S2: your password, two-step sign-in, the devices you are signed in on, and signing out here. */
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const confirm = useConfirm()
const when = useWhen()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('settingsNav.security')} · ${t('brand.name')}` })

type Session = components['schemas']['Session']
const { data: sessions, status, error, refresh } = useAsyncData('sessions', async () => (await call(useApi().GET('/auth/sessions'))).data ?? [], { default: () => [] as Session[] })
const columns = computed<SettingsColumn[]>(() => [
  { id: 'device', label: t('settingsUi.security.device'), primary: true },
  { id: 'ip', label: t('settingsUi.security.ip'), class: 'whitespace-nowrap' },
  { id: 'active', label: t('settingsUi.security.lastActive'), class: 'whitespace-nowrap' },
  { id: 'actions', label: t('settings.signOutDevice'), hideLabel: true, align: 'end' },
])
const others = computed(() => sessions.value.filter((s) => !s.current).length)
const deviceName = (s: Session) => (s.type === 'token' && s.name ? s.name : t('settings.browser'))
const revoke = async (s: Session) => {
  if (await run(s.id!, () => call(useApi().DELETE('/auth/sessions/{type}/{id}', { params: { path: { type: s.type!, id: s.id! } } })), t('settings.sessionEnded'))) await refresh()
}
async function revokeOthers() {
  if (!(await confirm({ title: t('settingsUi.security.othersTitle'), body: t('settingsUi.security.othersBody'), confirmLabel: t('settingsUi.security.others') }))) return
  if (await run('others', () => call(useApi().POST('/auth/sessions/sign-out-others')), t('settingsUi.security.othersDone'))) await refresh()
}
const signOut = () => session.signOut().catch(() => {}) // the answer does not matter: this device forgets the session

// ---- two-step sign-in: turning it on is its own page; turning it off and new codes ask here
const enabled = computed(() => !!session.user?.two_factor)
const mode = ref<'regenerate' | 'disable' | null>(null)
const asking = computed({ get: () => mode.value !== null, set: (v) => { if (!v) mode.value = null } })
const password = ref('')
const code = ref('')
const errors = reactive<{ password?: string; code?: string }>({})
const codes = ref<string[]>([])
const panel = ref(false)
// new codes are shown once: leaving with them on screen (or folded away on a phone) asks first
useUnsavedGuard(() => codes.value.length > 0)
function ask(m: 'regenerate' | 'disable') {
  password.value = code.value = ''
  errors.password = errors.code = undefined
  mode.value = m
}
async function submit() {
  const m = mode.value
  errors.password = password.value ? undefined : t('forms.required')
  errors.code = m === 'disable' && !code.value.trim() ? t('forms.required') : undefined
  if (!errors.password && !errors.code) {
    const ok = await run('two-factor', async () => {
      if (m === 'regenerate') codes.value = (await call(useApi().POST('/auth/two-factor/recovery-codes', { body: { password: password.value } }))).data.recovery_codes
      else await call(useApi().DELETE('/auth/two-factor', { body: { password: password.value, code: cleanCode(code.value) } }))
    }, undefined, (e) => {
      if (e instanceof ApiError && e.code === 'two-factor-locked') return t('twoFactor.errors.locked')
      if (!(e instanceof ApiError) || e.status !== 422) return undefined
      errors.password = e.field('password') ? t('twoFactor.errors.wrongPassword') : undefined
      errors.code = e.field('code') ? t('twoFactor.errors.wrongCode') : undefined
      return errors.password || errors.code ? true : undefined
    })
    if (ok) {
      mode.value = null
      password.value = code.value = ''
      if (m === 'regenerate') panel.value = true
      else { codes.value = []; toast.success(t('twoFactor.turnedOff')) }
      await session.load().catch(() => {})
      return
    }
  }
  await nextTick()
  focusFirstInvalid(document.getElementById('two-factor-form') ?? document)
}
const left = computed(() => session.user?.recovery_codes_left ?? null)
const notes = computed(() => [1, 2, 3].map((n) => t(`settingsUi.security.twoFactorNote${n}`)))
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('settingsUi.security.sub')" :panel="codes.length > 0" :aside-label="codes.length ? t('twoFactor.newCodes') : undefined">
    <PasswordCard @changed="refresh()" />

    <SettingsCard :title="t('twoFactor.title')" :description="t(enabled ? 'twoFactor.subOn' : 'twoFactor.subOff')">
      <template #actions><UiChip :tone="enabled ? 'ok' : 'mute'">{{ t(enabled ? 'twoFactor.on' : 'twoFactor.off') }}</UiChip></template>
      <SettingsRow :label="t('settingsUi.security.app')" :hint="t(enabled ? 'settingsUi.security.appOn' : 'settingsUi.security.appOff')" inline>
        <UiButton v-if="enabled" variant="danger-quiet" @click="ask('disable')">{{ t('twoFactor.turnOff') }}</UiButton>
        <UiButton v-else to="/settings/security/two-factor">{{ t('twoFactor.turnOn') }}</UiButton>
      </SettingsRow>
      <SettingsRow v-if="enabled" :label="t('settingsUi.security.codes')">
        <template #hint>
          <span v-if="left !== null" class="font-medium" :class="left > 3 ? 'text-success' : 'text-warning'">{{ t('settingsUi.security.codesLeft', { n: formatNumber(left, locale) }) }}</span>
          {{ t('settingsUi.security.codesHint') }}
        </template>
        <UiButton v-if="codes.length" @click="panel = true">{{ t('settingsUi.security.codesShow') }}</UiButton>
        <UiButton v-else variant="secondary" @click="ask('regenerate')">{{ t('twoFactor.newCodes') }}</UiButton>
      </SettingsRow>
    </SettingsCard>

    <SettingsCard :title="t('settings.sessions')" :description="t('settings.sessionsSub')">
      <SettingsTable :caption="t('settings.sessions')" :columns="columns" :rows="sessions" :row-key="(s) => `${s.type}-${s.id}`" :loading="status === 'pending'" :skeleton-rows="2" :error="!!error">
        <template #cell-device="{ row }">
          <span class="flex items-center gap-2.5">
            <UiIcon :name="row.type === 'token' ? 'phone' : 'monitor'" :size="16" class="shrink-0 text-muted" />
            <span class="min-w-0 font-medium"><bdi>{{ deviceName(row) }}</bdi></span>
            <UiChip v-if="row.current" tone="info">{{ t('settings.thisDevice') }}</UiChip>
          </span>
        </template>
        <template #cell-ip="{ row }"><span dir="ltr">{{ row.ip_address ?? '—' }}</span></template>
        <template #cell-active="{ row }">{{ row.current ? t('settingsUi.now') : when(row.last_active_at) || '—' }}</template>
        <template #cell-actions="{ row }">
          <UiButton v-if="!row.current" size="sm" variant="secondary" :label="`${t('settings.signOutDevice')}: ${deviceName(row)}`" :loading="busy === row.id" @click="revoke(row)">{{ t('settings.signOutDevice') }}</UiButton><span v-else />
        </template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
      </SettingsTable>
      <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
        <p class="text-caption text-muted">{{ t('settingsUi.security.unknown') }}</p>
        <UiButton v-if="others" size="sm" variant="secondary" :loading="busy === 'others'" @click="revokeOthers">{{ t('settingsUi.security.others') }}</UiButton>
      </div>
    </SettingsCard>

    <SettingsCard :title="t('settings.thisDevice')">
      <SettingsRow :label="t('settingsUi.security.here')" :hint="t('settingsUi.security.hereHint')" inline>
        <UiButton variant="danger-quiet" @click="signOut">{{ t('auth.signOut') }}</UiButton>
      </SettingsRow>
    </SettingsCard>

    <UiModal v-model="asking" size="sm" :title="mode ? t(`twoFactor.titles.${mode}`) : ''">
      <form v-if="mode" id="two-factor-form" class="flex flex-col gap-4" novalidate @submit.prevent="submit">
        <p class="text-muted">{{ t(`twoFactor.passwordIntro.${mode}`) }}</p>
        <UiInput v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" dir="ltr" :error="errors.password" />
        <UiInput v-if="mode === 'disable'" v-model="code" :label="t('twoFactor.codeOrRecovery')" autocomplete="one-time-code" dir="ltr" :error="errors.code" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="mode = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="two-factor-form" :variant="mode === 'disable' ? 'danger' : 'primary'" :loading="busy === 'two-factor'">{{ t(mode === 'disable' ? 'twoFactor.turnOff' : 'twoFactor.continue') }}</UiButton>
      </template>
    </UiModal>

    <template #aside>
      <UiEndPanel v-if="codes.length" :title="t('twoFactor.newCodes')" :subtitle="t('settingsUi.security.codesNew')" @close="codes = []">
        <SettingsCard :title="t('settingsUi.security.codesKeep')" :description="t('settingsUi.security.codesOnce')" :level="3" padded><RecoveryCodes :codes="codes" /></SettingsCard>
        <template #footer><UiButton block @click="codes = []; panel = false">{{ t('twoFactor.saved') }}</UiButton></template>
      </UiEndPanel>
      <SettingsNotes v-else :title="t('twoFactor.title')" :items="notes" />
    </template>
  </SettingsFrame>
</template>
