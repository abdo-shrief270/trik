<script setup lang="ts">
import type { components } from '~/types/api'
import { SHEET_FIELDS, SHEET_LETTERS, defaultSheetColumns, healthKey, sheetColumnsProblem, spreadsheetId } from '../../../../utils/stores'

/** S32, Google Sheets (#120): which spreadsheet and tab, which column holds what, and the sheet's language. */
type Columns = components['schemas']['SheetSettings']['columns']
const { t, locale } = useI18n()
const { can } = usePermissions()
const when = useWhen()
const { store, status, error, refresh } = useStore()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('stores.sheet.title')} · ${t('brand.name')}` })
const mayEdit = computed(() => can('commerce.stores.manage'))
const sheet = computed(() => store.value?.sheet ?? null)

const form = useSettingsDraft(() => {
  if (!store.value) return null
  const s = sheet.value
  return {
    link: s ? `https://docs.google.com/spreadsheets/d/${s.spreadsheet_id}` : '',
    tab: s?.sheet ?? '',
    language: (s?.language === 'en' ? 'en' : 'ar') as string,
    columns: Object.fromEntries(SHEET_FIELDS.map((f) => [f, (s ? (s.columns as Record<string, string>)[f] : defaultSheetColumns()[f]) ?? ''])) as Record<string, string>,
  }
})
const draft = form.draft
// a sheet that is not set up yet can be saved as soon as it is filled in, even with the suggested columns
const dirty = computed(() => form.changes.value)
const errors = ref<{ link?: string; tab?: string; columns?: string }>({})
const letterOptions = computed(() => [{ value: '', label: t('stores.sheet.notUsed') }, ...SHEET_LETTERS.map((l) => ({ value: l, label: l }))])
const languageOptions = computed(() => [{ value: 'ar', label: t('stores.sheet.languageAr') }, { value: 'en', label: t('stores.sheet.languageEn') }])

async function save() {
  const d = draft.value
  if (!store.value || !d) return
  const id = spreadsheetId(d.link)
  const picked = Object.fromEntries(Object.entries(d.columns).filter(([, l]) => !!l))
  const problem = sheetColumnsProblem(picked)
  errors.value = {
    link: id ? undefined : t('stores.sheet.linkInvalid'),
    tab: d.tab.trim() ? undefined : t('stores.sheet.tabRequired'),
    columns: problem ? t(`stores.sheet.${problem}`) : undefined,
  }
  if (!id || !d.tab.trim() || problem || !picked.order_number || !picked.status) {
    await nextTick()
    return void focusFirstInvalid()
  }
  const columns = { ...picked, order_number: picked.order_number, status: picked.status } as Columns
  const target = store.value.id
  if (await run('save', async () => {
    await call(useApi().PUT('/commerce/stores/{store}/sheet', { params: { ...inWorkspace(), path: { store: target } }, body: { spreadsheet: id, sheet: d.tab.trim(), columns, language: d.language as 'ar' | 'en' } }))
    form.commit({ ...d })
  }, t('stores.sheet.saved'), (e) => {
    if (!(e instanceof ApiError)) return undefined
    if (['sheet-not-found', 'sheet-access-denied'].includes(e.code)) { errors.value = { link: t(`stores.health.${e.code}`) }; return true }
    return t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem)))
  })) await navigateTo('/settings/stores')
}
const notes = computed(() => [1, 2, 3].map((n) => t(`settingsUi.sheet.note${n}`)))
</script>

<template>
  <SettingsFrame title="Google Sheets" back="/settings/stores" :back-label="t('settingsNav.stores')" feature="commerce" permission="commerce.stores.view" :dirty="mayEdit && draft ? dirty : undefined" :save-label="t('stores.sheet.save')" :saving="busy === 'save'" @save="save" @discard="form.reset(); errors = {}">
    <template #actions><UiChip v-if="store && !sheet" class="max-md:hidden" tone="warn">{{ t('settingsUi.sheet.notYet') }}</UiChip></template>
    <UiErrorState v-if="error" :message="t('errors.generic')" @retry="refresh()" />
    <UiSkeletonRows v-else-if="status === 'pending' && !store" shape="cards" :rows="3" />
    <UiProblemState v-else-if="!store || store.platform !== 'sheets' || !draft" kind="not-found"><UiButton to="/settings/stores" variant="secondary" size="sm">{{ t('settingsNav.stores') }}</UiButton></UiProblemState>
    <template v-else>
      <UiAlert v-if="healthKey(store.health)" tone="danger" :title="t(healthKey(store.health)!)"><template v-if="store.health.last_error_at">{{ when(store.health.last_error_at) }}</template></UiAlert>
      <SettingsCard :title="t('settingsUi.sheet.account')">
        <SettingsRow :label="store.account ?? '—'" inline><UiChip :tone="store.status === 'active' ? 'ok' : 'warn'">{{ t(`stores.status.${store.status}`) }}</UiChip></SettingsRow>
      </SettingsCard>
      <SettingsCard :title="t('settingsUi.sheet.spreadsheet')" :description="t('stores.sheet.intro')">
        <SettingsRow :label="t('stores.sheet.link')" :hint="t('stores.sheet.linkHint')" stack>
          <div class="w-full">
            <UiInput v-model="draft.link" dir="ltr" type="url" :label="t('stores.sheet.link')" hide-label :error="errors.link" autocomplete="off" :disabled="!mayEdit" @update:model-value="errors.link = undefined" />
            <p v-if="sheet?.title && store.url" class="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-caption"><span class="flex items-center gap-1.5"><UiIcon name="check" :size="14" class="text-success" /><bdi>{{ sheet.title }}</bdi></span><a :href="store.url" target="_blank" rel="noopener noreferrer" class="text-indigo hover:underline">{{ t('stores.sheet.open') }}</a></p>
          </div>
        </SettingsRow>
        <SettingsRow :label="t('stores.sheet.tab')" :hint="t('stores.sheet.tabHint')"><UiInput v-model="draft.tab" :label="t('stores.sheet.tab')" hide-label :error="errors.tab" autocomplete="off" :maxlength="100" :disabled="!mayEdit" @update:model-value="errors.tab = undefined" /></SettingsRow>
        <SettingsRow :label="t('stores.sheet.language')" :hint="t('stores.sheet.languageHint')"><UiSegmented v-model="draft.language" :label="t('stores.sheet.language')" :options="languageOptions" class="max-md:[&>*]:flex-1" /></SettingsRow>
      </SettingsCard>
      <SettingsCard :title="t('stores.sheet.columns')" :description="t('stores.sheet.columnsHint')">
        <p v-if="errors.columns" class="px-4 py-2.5 text-caption text-danger" role="alert">{{ errors.columns }}</p>
        <SettingsRow v-for="f in SHEET_FIELDS" :key="f" :label="t(`stores.sheet.field.${f}`)" inline>
          <template v-if="f === 'order_number' || f === 'status'" #label-end><UiChip tone="out">{{ t('settingsUi.sheet.required') }}</UiChip></template>
          <UiSelect v-model="draft.columns[f]!" class="w-36" :label="t(`stores.sheet.field.${f}`)" hide-label :options="letterOptions" :required="f === 'order_number' || f === 'status'" :disabled="!mayEdit" />
        </SettingsRow>
      </SettingsCard>
      <UiAlert tone="info">{{ t('stores.sheet.rule') }}</UiAlert>
    </template>
    <template #aside><SettingsNotes :title="t('settingsUi.sheet.working')" :items="notes" :href="helpUrl('connect-sheets', locale)" /></template>
  </SettingsFrame>
</template>
