<script setup lang="ts">
import type { components } from '~/types/api'
import { STORE_SETTINGS, backfillView, canImport, healthKey, type Platform } from '../utils/stores'

/** S10's end panel: one store's health, what Trik tells it (each switch is saved at once), and its other pages. */
const props = defineProps<{ store: components['schemas']['Store']; name: string; brand: string; detail: string; canManage: boolean; saving: string | null; connecting: boolean; developer: boolean }>()
const emit = defineEmits<{ close: []; set: [key: string, value: boolean]; backfill: []; reconnect: []; disconnect: [] }>()
const { t, locale } = useI18n()
const s = computed(() => props.store)
const active = computed(() => s.value.status === 'active')
const problem = computed(() => (active.value ? healthKey(s.value.health) : null))
const sheets = computed(() => s.value.platform === 'sheets')
const when = (iso?: string | null) => (iso ? formatDateTime(iso, locale.value) : t('stores.notYet'))
const num = (n: number) => formatNumber(n, locale.value)
const back = computed(() => backfillView(s.value.backfill))
const facts = computed(() => [
  { label: t('settingsUi.status'), value: t(`stores.status.${s.value.status}`), tone: active.value ? (problem.value ? 'bad' as const : 'ok' as const) : 'warn' as const },
  ...(sheets.value ? [] : [{ label: t('stores.lastHeard'), value: when(s.value.last_webhook_at) }]),
  ...(sheets.value || s.value.health.last_sync_at ? [{ label: t('stores.lastSync'), value: when(s.value.health.last_sync_at) }] : []),
  ...(sheets.value || s.value.platform === 'custom' ? [] : [{ label: t('stores.import'), value: t(`stores.backfill.${back.value.key}`, { ...back.value.params, since: formatDate(s.value.backfill.since, locale.value) }) }]),
  ...(s.value.counts.products + s.value.counts.customers + s.value.counts.open_carts > 0 ? [{ label: t('stores.counts.title'), value: t('stores.counts.line', { products: num(s.value.counts.products), customers: num(s.value.counts.customers), carts: num(s.value.counts.open_carts) }) }] : []),
])
const settings = computed(() => STORE_SETTINGS[s.value.platform as Platform] ?? [])
const value = (key: string) => (s.value.settings as Record<string, boolean | undefined>)[key] ?? false
</script>

<template>
  <UiEndPanel :title="name" @close="emit('close')">
    <template #avatar><StoreMark :platform="store.platform" /></template>
    <template #subtitle>{{ brand }}<template v-if="detail"> · <bdi dir="ltr">{{ detail }}</bdi></template></template>

    <UiAlert v-if="store.status === 'uninstalled'" tone="warning">{{ t('stores.uninstalledHint') }}</UiAlert>
    <UiAlert v-else-if="problem" tone="danger" :title="t(problem)">
      <span v-if="store.health.last_error === 'sheet-invalid-status' && store.health.last_error_detail" class="block" dir="auto">{{ t('stores.health.rows', { rows: store.health.last_error_detail }) }}</span>
      <template v-if="store.health.last_error_at">{{ when(store.health.last_error_at) }}</template>
    </UiAlert>
    <UiAlert v-else-if="sheets && active && !store.sheet" tone="info">{{ t('stores.sheet.notSetUp') }}</UiAlert>

    <SettingsCard :title="t('settingsUi.stores.health')" :level="3" padded>
      <SettingsFacts :facts="facts" />
      <p v-if="store.backfill.status === 'failed' && store.backfill.error" class="mt-1 text-caption text-muted">{{ store.backfill.error }}</p>
      <div v-if="active && (canManage || store.url)" class="mt-3 flex flex-wrap gap-2 empty:hidden">
        <UiButton v-if="canManage && canImport(store) && !back.busy" size="sm" variant="secondary" @click="emit('backfill')">{{ t(sheets ? 'stores.syncNow' : 'stores.reimport') }}</UiButton>
        <UiButton v-if="sheets && canManage" size="sm" :variant="store.sheet ? 'secondary' : 'primary'" :to="`/settings/stores/${store.id}/sheet`">{{ t(store.sheet ? 'stores.sheet.change' : 'stores.sheet.setUp') }}</UiButton>
        <UiButton v-if="sheets && store.url" size="sm" variant="secondary" :to="store.url" target="_blank" rel="noopener noreferrer">{{ t('stores.sheet.open') }}<UiIcon name="externalLink" :size="12" /></UiButton>
      </div>
    </SettingsCard>

    <SettingsCard v-if="active && settings.length" :title="t('stores.writeBack')" :description="t('settingsUi.savedAtOnce')" :level="3">
      <SettingsRow v-for="key in settings" :key="key" inline :label="t(`stores.settings.${store.platform}.${key}.label`)" :hint="t(`stores.settings.${store.platform}.${key}.hint`)">
        <UiSwitch :model-value="value(key)" :label="t(`stores.settings.${store.platform}.${key}.label`)" hide-label :disabled="!canManage" :loading="saving === `${store.id}:${key}`" @update:model-value="emit('set', key, $event)" />
      </SettingsRow>
    </SettingsCard>

    <SettingsCard v-if="developer" :level="3"><SettingsRow :label="t('stores.dev.title')" :hint="t('settingsUi.stores.devHint')" :to="`/settings/stores/${store.id}/developer`" /></SettingsCard>

    <template v-if="canManage" #footer>
      <UiButton v-if="store.platform !== 'custom' && (!active || problem)" size="sm" variant="secondary" :loading="connecting" @click="emit('reconnect')">{{ t('stores.reconnect') }}</UiButton>
      <UiButton v-if="active" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('disconnect')">{{ t('stores.disconnect') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
