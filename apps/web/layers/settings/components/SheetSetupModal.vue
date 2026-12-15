<script setup lang="ts">
import type { components } from '~/types/api'
import { SHEET_FIELDS, SHEET_LETTERS, defaultSheetColumns, sheetColumnsProblem, spreadsheetId } from '../utils/stores'

type Store = components['schemas']['Store']
type Columns = components['schemas']['SheetSettings']['columns']

// Google Sheets (#120): which spreadsheet and tab, which column holds what, and the sheet's language.
const props = defineProps<{ store: Store | null }>()
const emit = defineEmits<{ saved: [store: Store] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()

const link = ref('')
const tab = ref('')
const language = ref<'ar' | 'en'>('ar')
const columns = ref<Record<string, string>>(defaultSheetColumns())
const errors = ref<{ link?: string; tab?: string; columns?: string }>({})
const saving = ref(false)

watch(open, (o) => {
  if (!o || !props.store) return
  const sheet = props.store.sheet
  link.value = sheet ? `https://docs.google.com/spreadsheets/d/${sheet.spreadsheet_id}` : ''
  tab.value = sheet?.sheet ?? ''
  language.value = sheet?.language === 'en' ? 'en' : 'ar'
  columns.value = sheet ? { ...(sheet.columns as Record<string, string>) } : defaultSheetColumns()
  errors.value = {}
})

const letterOptions = computed(() => [{ value: '', label: t('stores.sheet.notUsed') }, ...SHEET_LETTERS.map((l) => ({ value: l, label: l }))])
const languageOptions = computed(() => [{ value: 'ar', label: t('stores.sheet.languageAr') }, { value: 'en', label: t('stores.sheet.languageEn') }])

async function save() {
  if (!props.store) return
  const id = spreadsheetId(link.value)
  const picked = Object.fromEntries(Object.entries(columns.value).filter(([, l]) => !!l))
  const problem = sheetColumnsProblem(picked)
  errors.value = {
    link: id ? undefined : t('stores.sheet.linkInvalid'),
    tab: tab.value.trim() ? undefined : t('stores.sheet.tabRequired'),
    columns: problem ? t(`stores.sheet.${problem}`) : undefined,
  }
  if (!id || !tab.value.trim() || problem || !picked.order_number || !picked.status) return
  saving.value = true
  try {
    const res = await call(useApi().PUT('/commerce/stores/{store}/sheet', {
      params: { ...inWorkspace(), path: { store: props.store.id } },
      body: { spreadsheet: id, sheet: tab.value.trim(), columns: { ...picked, order_number: picked.order_number, status: picked.status } as Columns, language: language.value },
    }))
    if (res.data) emit('saved', res.data)
    toast.success(t('stores.sheet.saved'))
    open.value = false
  } catch (e) {
    if (e instanceof ApiError && ['sheet-not-found', 'sheet-access-denied'].includes(e.code ?? '')) errors.value = { link: t(`stores.health.${e.code}`) }
    else toast.error(e instanceof ApiError ? t(`stores.errors.${e.code}`, t(problemMessageKey(e.problem))) : t('errors.generic'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="lg" :title="t('stores.sheet.title')">
    <form id="sheet-setup" class="space-y-5" novalidate @submit.prevent="save">
      <p class="text-[15px] text-muted">{{ t('stores.sheet.intro') }}</p>
      <UiInput v-model="link" dir="ltr" type="url" :label="t('stores.sheet.link')" :hint="t('stores.sheet.linkHint')" :error="errors.link" autocomplete="off" />
      <div class="grid gap-4 sm:grid-cols-2">
        <UiInput v-model="tab" :label="t('stores.sheet.tab')" :hint="t('stores.sheet.tabHint')" :error="errors.tab" autocomplete="off" />
        <UiSelect v-model="language" :label="t('stores.sheet.language')" :options="languageOptions" :hint="t('stores.sheet.languageHint')" />
      </div>
      <fieldset>
        <legend class="text-[15px] font-semibold">{{ t('stores.sheet.columns') }}</legend>
        <p class="mt-0.5 text-sm text-muted">{{ t('stores.sheet.columnsHint') }}</p>
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
          <UiSelect
            v-for="f in SHEET_FIELDS" :key="f" :model-value="columns[f] ?? ''"
            :label="t(`stores.sheet.field.${f}`)"
            :options="letterOptions" :required="f === 'order_number' || f === 'status'" @update:model-value="(v: string) => (columns[f] = v)"
          />
        </div>
        <p v-if="errors.columns" class="mt-2 text-sm text-danger" role="alert">{{ errors.columns }}</p>
      </fieldset>
      <UiAlert tone="info">{{ t('stores.sheet.rule') }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="open = false">{{ t('stores.cancel') }}</UiButton>
      <UiButton type="submit" form="sheet-setup" :loading="saving">{{ t('stores.sheet.save') }}</UiButton>
    </template>
  </UiModal>
</template>
