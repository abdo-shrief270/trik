<script setup lang="ts">
import { CURRENCIES, searchZones, settingsPatch, timeZones, zoneName } from '../../utils/workspace'

/**
 * S3, workspace settings (#92): the name (read only: the API has no rename yet), the time zone and the currency.
 * Every member sees them; changing needs `workspace.workspace.update`.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
const { settings, status, refresh } = useWorkspaceSettings()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('workspaceSettings.title')} · ${t('brand.name')}` })

const mayEdit = computed(() => can('workspace.workspace.update'))
// what could not be read shows as the defaults, with a line saying so
const form = useSettingsDraft(() => (status.value === 'pending' && !settings.value ? null : { timezone: settings.value?.timezone || 'Africa/Cairo', currency: (settings.value?.currency || 'EGP') as string }))
const draft = form.draft

// ---- time zone: a search box that narrows the list below it
const query = ref('')
const now = new Date()
const zone = computed(() => draft.value?.timezone ?? 'Africa/Cairo')
const zones = computed(() => timeZones(zone.value))
const zoneLabel = (z: string) => zoneOffsetLabel(z, now)
const zoneOptions = computed(() => searchZones(zones.value, query.value, zoneLabel, zone.value).map((z) => ({ value: z, label: `${zoneName(z)} (${zoneLabel(z)})` })))
const found = computed(() => (query.value.trim() ? Math.max(0, zoneOptions.value.length - (zoneOptions.value.some((o) => o.value === zone.value) ? 1 : 0)) : null))
const currencies = computed(() => CURRENCIES.map((c) => ({ value: c, label: t('workspaceSettings.currencyOption', { name: t(`workspaceSettings.currencies.${c}`), code: c }) })))

const zoneError = ref<string>()
watch(zone, () => { zoneError.value = undefined })
async function save() {
  const body = draft.value && settingsPatch(form.base.value ?? {}, draft.value) // against what the form showed: with the settings unread, only what was changed
  if (!body) return form.reset()
  await run('save', async () => {
    await call(useApi().PATCH('/workspace/settings', { params: inWorkspace(), body }))
    form.commit({ ...draft.value! })
    await refresh()
  }, t('workspaceSettings.saved'), (e) => {
    if (!(e instanceof ApiError) || !e.field('timezone')) return undefined
    zoneError.value = t('workspaceSettings.errors.timezone')
    return true
  })
}
async function copyId() {
  try { await navigator.clipboard.writeText(session.workspaceId ?? ''); toast.success(t('settingsUi.secret.copied')) } catch { toast.error(t('settingsUi.secret.copyFailed')) }
}
const examples = computed(() => [
  { label: t('settingsUi.workspace.exampleDate'), value: formatDateTime(now, locale.value, zone.value) },
  { label: t('settingsUi.workspace.exampleAmount'), value: draft.value ? formatMoney({ amount: 125000, currency: draft.value.currency }, locale.value) : null },
  { label: t('settingsNav.teamHours'), value: zoneLabel(zone.value), ltr: true },
])
</script>

<template>
  <SettingsFrame :subtitle="t('workspaceSettings.sub')" :dirty="mayEdit ? form.changes.value : undefined" :saving="busy === 'save'" @save="save" @discard="form.reset()">
    <UiAlert v-if="status === 'success' && !settings" tone="warning">{{ t('workspaceSettings.unread') }}</UiAlert>
    <SettingsCard :title="t('workspaceSettings.title')" :description="permsLoaded && !mayEdit ? t('workspaceSettings.readOnly') : undefined">
      <SettingsRow :label="t('workspaceSettings.name')" :hint="t('workspaceSettings.nameHint')">
        <span class="flex min-w-0 items-center gap-2 md:justify-end"><bdi class="min-w-0 truncate font-medium">{{ session.workspace?.name }}</bdi><UiButton size="sm" variant="secondary" to="/support">{{ t('settingsUi.workspace.askSupport') }}</UiButton></span>
      </SettingsRow>
      <SettingsRow :label="t('settingsUi.workspace.id')" :hint="t('settingsUi.workspace.idHint')">
        <span class="flex min-w-0 items-center gap-1 md:justify-end"><code class="min-w-0 truncate text-caption" dir="ltr">{{ session.workspaceId }}</code><UiButton icon="copy" size="sm" variant="ghost" :label="t('settingsUi.workspace.copyId')" @click="copyId" /></span>
      </SettingsRow>
    </SettingsCard>

    <SettingsCard :title="t('settingsUi.workspace.formats')">
      <template v-if="draft">
        <SettingsRow :label="t('workspaceSettings.timezone')" :hint="t('workspaceSettings.zoneNow', { time: formatDateTime(now, locale, zone) })">
          <div class="flex w-full flex-col gap-2">
            <UiSearchField v-if="mayEdit" v-model="query" :label="t('workspaceSettings.zoneSearch')" :placeholder="t('workspaceSettings.zoneSearchHint')" />
            <UiSelect v-model="draft.timezone" :label="t('workspaceSettings.zonePick')" hide-label :options="zoneOptions" :disabled="!mayEdit" :error="zoneError" />
            <p v-if="found !== null" class="text-caption text-muted" role="status">{{ found ? t('workspaceSettings.zoneFound', { n: formatNumber(found, locale) }, found) : t('workspaceSettings.zoneNone') }}</p>
          </div>
        </SettingsRow>
        <SettingsRow :label="t('workspaceSettings.currency')" :hint="t('workspaceSettings.currencyHint')">
          <UiSelect v-model="draft.currency" :label="t('workspaceSettings.currency')" hide-label :options="currencies" :disabled="!mayEdit" />
        </SettingsRow>
      </template>
      <div v-else class="p-4"><UiSkeletonRows shape="lines" :rows="3" /></div>
    </SettingsCard>

    <SettingsCard v-if="session.workspace?.role === 'owner'" :title="t('settingsUi.workspace.danger')" tone="danger">
      <SettingsRow :label="t('settingsUi.workspace.delete')" :hint="t('settingsUi.workspace.deleteHint')"><UiButton variant="danger-quiet" to="/support">{{ t('settingsUi.workspace.askSupport') }}</UiButton></SettingsRow>
    </SettingsCard>

    <template #aside>
      <SettingsCard :title="t('settingsUi.workspace.examples')" :description="t('settingsUi.workspace.examplesSub')" padded><SettingsFacts :facts="examples" /></SettingsCard>
      <SettingsNotes :title="t('settingsUi.goodToKnow')" :items="[t('settingsUi.workspace.note1'), t('settingsUi.workspace.note2')]" :href="helpUrl('workspace-settings', locale)" />
    </template>
  </SettingsFrame>
</template>
