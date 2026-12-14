<script setup lang="ts">
import { CURRENCIES, searchZones, settingsPatch, timeZones, zoneName } from '../../utils/workspace'

/**
 * Workspace settings (#92): the name (read only: the API has no rename yet), the time zone and the currency. Every
 * member sees them; changing needs `workspace.workspace.update`.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
const { settings, status, refresh } = useWorkspaceSettings()
useHead({ title: () => `${t('workspaceSettings.title')} · ${t('brand.name')}` })

const mayEdit = computed(() => can('workspace.workspace.update'))
const draft = reactive({ timezone: 'Africa/Cairo', currency: 'EGP' })
watch(settings, (s) => Object.assign(draft, { timezone: s?.timezone || 'Africa/Cairo', currency: s?.currency || 'EGP' }), { immediate: true })

// ---- time zone: a search box that narrows the list below it
const query = ref('')
const now = new Date()
const zones = computed(() => timeZones(draft.timezone))
const zoneLabel = (zone: string) => zoneOffsetLabel(zone, now)
const zoneOptions = computed(() => searchZones(zones.value, query.value, zoneLabel, draft.timezone).map((z) => ({ value: z, label: `${zoneName(z)} (${zoneLabel(z)})` })))
const found = computed(() => (query.value.trim() ? Math.max(0, zoneOptions.value.length - (zoneOptions.value.some((o) => o.value === draft.timezone) ? 1 : 0)) : null))
const clock = computed(() => formatDateTime(now, locale.value, draft.timezone))

const currencies = computed(() => CURRENCIES.map((c) => ({ value: c, label: t('workspaceSettings.currencyOption', { name: t(`workspaceSettings.currencies.${c}`), code: c }) })))

const patch = computed(() => settingsPatch(settings.value ?? {}, draft))
const saving = ref(false)
const failure = ref('')
async function save() {
  if (!patch.value || saving.value) return
  saving.value = true
  failure.value = ''
  try {
    await call(useApi().PATCH('/workspace/settings', { params: inWorkspace(), body: patch.value }))
    await refresh()
    toast.success(t('workspaceSettings.saved'))
  } catch (e) {
    failure.value = t(e instanceof ApiError && e.field('timezone') ? 'workspaceSettings.errors.timezone' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsFrame>
    <UiCard :title="t('workspaceSettings.title')" :description="t('workspaceSettings.sub')">
      <template #help><UiHelp :title="t('workspaceSettings.title')" :href="helpUrl('workspace-settings', locale)">{{ t('workspaceSettings.help') }}</UiHelp></template>

      <div v-if="status === 'pending' && !settings" class="space-y-4"><UiSkeleton v-for="n in 3" :key="n" class="h-11" /></div>
      <form v-else class="space-y-6" novalidate @submit.prevent="save">
        <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
        <UiAlert v-if="status === 'success' && !settings" tone="warning">{{ t('workspaceSettings.unread') }}</UiAlert>

        <dl>
          <dt class="text-sm font-semibold">{{ t('workspaceSettings.name') }}</dt>
          <dd class="mt-1 text-body"><bdi>{{ session.workspace?.name }}</bdi></dd>
          <dd class="mt-1 text-caption text-muted">{{ t('workspaceSettings.nameHint') }}</dd>
        </dl>

        <fieldset class="space-y-3" :disabled="!mayEdit">
          <legend class="text-sm font-semibold">{{ t('workspaceSettings.timezone') }}</legend>
          <UiSearchField v-model="query" :label="t('workspaceSettings.zoneSearch')" :placeholder="t('workspaceSettings.zoneSearchHint')" :disabled="!mayEdit" />
          <UiSelect v-model="draft.timezone" :label="t('workspaceSettings.zonePick')" hide-label :options="zoneOptions" :disabled="!mayEdit" :hint="t('workspaceSettings.zoneNow', { time: clock })" />
          <p v-if="found !== null" class="text-caption text-muted" role="status">{{ found ? t('workspaceSettings.zoneFound', { n: formatNumber(found, locale) }) : t('workspaceSettings.zoneNone') }}</p>
        </fieldset>

        <div class="max-w-sm">
          <UiSelect v-model="draft.currency" :label="t('workspaceSettings.currency')" :options="currencies" :disabled="!mayEdit" :hint="t('workspaceSettings.currencyHint')" />
        </div>

        <p v-if="permsLoaded && !mayEdit" class="text-caption text-muted">{{ t('workspaceSettings.readOnly') }}</p>
        <div v-else class="flex justify-end">
          <UiButton type="submit" :loading="saving" :disabled="!patch">{{ t('workspaceSettings.save') }}</UiButton>
        </div>
      </form>
    </UiCard>
  </SettingsFrame>
</template>
