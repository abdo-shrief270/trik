<script setup lang="ts">
import type { SettingsColumn } from '../../../settings/utils/phoneTable'
import { useQuickReplies, type QuickReply } from '../../composables/useInboxTools'
import { cleanShortcut } from '../../utils/tools'

// S23, quick replies (#64): saved answers the team inserts by typing `/` in a chat. Shared ones belong to the team
// (inbox.quick_replies.manage); personal ones only their owner sees.
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const quick = useQuickReplies()
const when = useWhen()
const session = useSessionStore()
useHead({ title: () => `${t('settingsNav.quickReplies')} · ${t('brand.name')}` })
onMounted(() => quick.load(true))
watch(() => session.workspaceId, () => { quick.list.value = []; void quick.load(true) })

const canShare = computed(() => can('inbox.quick_replies.manage'))
const canUse = computed(() => can('inbox.conversations.reply'))
const mayEdit = (r: QuickReply) => (r.shared ? canShare.value : true)
const MAX = 500
const scope = ref('all')
const search = ref('')
const language = ref('all')
const sort = ref('used')
const all = computed(() => quick.list.value)
const tabs = computed(() => [{ value: 'all', label: t('quickPage.all'), count: all.value.length }, { value: 'shared', label: t('inbox.quick.group.shared'), count: all.value.filter((r) => r.shared).length }, { value: 'personal', label: t('inbox.quick.group.personal'), count: all.value.filter((r) => !r.shared).length }])
const text = (r: QuickReply) => (locale.value === 'ar' ? r.body_ar || r.body_en : r.body_en || r.body_ar) ?? ''
const shown = computed(() => {
  const q = search.value.trim().toLocaleLowerCase().replace(/^\//, '')
  const rows = all.value.filter((r) => (scope.value === 'all' || r.shared === (scope.value === 'shared')) && (language.value === 'all' || (language.value === 'ar' ? r.body_ar : r.body_en)) && (!q || `${r.shortcut} ${r.title} ${r.body_ar ?? ''} ${r.body_en ?? ''}`.toLocaleLowerCase().includes(q)))
  if (sort.value === 'name') return rows.sort((a, b) => a.shortcut.localeCompare(b.shortcut))
  if (sort.value === 'recent') return rows.sort((a, b) => (b.last_used_at ?? '').localeCompare(a.last_used_at ?? ''))
  return rows.sort((a, b) => b.usage_count - a.usage_count)
})
const filtered = computed(() => !!search.value.trim() || language.value !== 'all' || scope.value !== 'all')
const clear = () => { search.value = ''; language.value = 'all'; scope.value = 'all' }
const columns = computed<SettingsColumn[]>(() => [
  { id: 'shortcut', label: t('inbox.quick.form.shortcut'), primary: true }, { id: 'title', label: t('inbox.quick.form.title') }, { id: 'text', phone: 'block', label: t('quickPage.text'), class: 'min-w-40' }, { id: 'in', label: t('quickPage.in') },
  { id: 'used', phone: 'line', phoneLabel: true, label: t('discounts.used'), numeric: true }, { id: 'last', phoneLabel: true, label: t('quickPage.last') }, { id: 'who', phone: 'chip', label: t('quickPage.who') },
])
const VARIABLES = ['customer_name', 'order_number', 'order_total', 'tracking_link'] as const

const { item: editing, panel, dirty, open } = useDirtyPanel<QuickReply>()
const blank = { title: '', shortcut: '', body_ar: '', body_en: '', shared: false }
const form = reactive({ ...blank })
const original = ref('')
const errors = reactive<{ title?: string; shortcut?: string; body?: string }>({})
const failure = ref('')
const saving = ref(false)
watch(editing, (r) => {
  Object.assign(form, r ? { title: r.title, shortcut: r.shortcut, body_ar: r.body_ar ?? '', body_en: r.body_en ?? '', shared: r.shared } : { ...blank, shared: scope.value === 'shared' && canShare.value })
  original.value = JSON.stringify(form)
  Object.assign(errors, { title: undefined, shortcut: undefined, body: undefined })
  failure.value = ''
})
watch(form, () => { dirty.value = editing.value !== undefined && JSON.stringify(form) !== original.value })
const editable = computed(() => (editing.value ? mayEdit(editing.value) : canUse.value))
async function save() {
  const shortcut = cleanShortcut(form.shortcut)
  errors.title = form.title.trim() ? undefined : t('inbox.quick.form.errors.title')
  errors.shortcut = shortcut ? undefined : t('inbox.quick.form.errors.shortcut')
  errors.body = form.body_ar.trim() || form.body_en.trim() ? undefined : t('inbox.quick.form.errors.body')
  failure.value = ''
  if (errors.title || errors.shortcut || errors.body || !shortcut || saving.value) return
  saving.value = true
  const body = { title: form.title.trim(), shortcut, body_ar: form.body_ar.trim() || null, body_en: form.body_en.trim() || null, shared: form.shared }
  try {
    if (editing.value) await call(useApi().PATCH('/inbox/quick-replies/{quickReply}', { params: { ...inWorkspace(), path: { quickReply: editing.value.id } }, body }))
    else await call(useApi().POST('/inbox/quick-replies', { params: inWorkspace(), body }))
    await open(undefined, true)
    toast.success(t('inbox.quick.saved'))
    void quick.load(true)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'shortcut-taken') errors.shortcut = t('inbox.quick.form.errors.taken')
    else if (e instanceof ApiError && e.code === 'too-many-quick-replies') failure.value = t('inbox.quick.form.errors.tooMany')
    else if (e instanceof ApiError && e.status === 422 && e.field('shortcut')) errors.shortcut = t('inbox.quick.form.errors.shortcut')
    else failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
async function remove(r: QuickReply) {
  if (!(await confirm({ title: t('inbox.quick.deleteTitle', { name: r.title }), body: t('inbox.quick.deleteBody'), confirmLabel: t('inbox.quick.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/inbox/quick-replies/{quickReply}', { params: { ...inWorkspace(), path: { quickReply: r.id } } }))
    await open(undefined, true)
    toast.success(t('inbox.quick.deleted'))
    void quick.load(true)
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
const subtitle = computed(() => { const r = editing.value; return r ? [r.usage_count ? t(`inbox.quick.used.${pluralForm(r.usage_count, locale.value)}`, { n: formatNumber(r.usage_count, locale.value) }) : t('inbox.quick.neverUsed'), r.last_used_at ? t('inbox.quick.lastUsed', { when: when(r.last_used_at) }) : ''].filter(Boolean).join(' · ') : undefined })
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :title="t('inbox.quick.title')" :subtitle="t('quickPage.sub')" panel wide permission="inbox.conversations.reply" :aside-label="t('quickPage.one')">
    <template v-if="canUse" #actions><UiButton data-new-reply @click="open(null)"><UiIcon name="plus" :size="16" />{{ t('inbox.quick.new') }}</UiButton></template>
    <UiErrorState v-if="quick.error.value" :message="t(problemMessageKey(quick.error.value.problem))" :request-id="quick.error.value.problem.requestId" @retry="quick.load(true)" />
    <UiEmptyState v-else-if="!quick.loading.value && !all.length" variant="first-run" icon="rules" :title="t('inbox.quick.emptyTitle')" :body="t('inbox.quick.emptyBody')" :steps="[t('inbox.quick.step1'), t('inbox.quick.step2')]" :learn-more-href="helpUrl('quick-replies', locale)">
      <UiButton v-if="canUse" @click="open(null)">{{ t('inbox.quick.new') }}</UiButton>
    </UiEmptyState>
    <template v-else>
      <div class="flex flex-wrap items-center gap-2.5">
        <UiSegmented v-model="scope" size="sm" :label="t('quickPage.who')" :options="tabs" />
        <UiSearchField v-model="search" class="w-full md:w-64" :label="t('quickPage.search')" :placeholder="t('quickPage.search')" />
        <UiSelect v-model="language" class="min-w-0 flex-1 md:w-40 md:flex-none" :label="t('shipping.language')" hide-label :options="[{ value: 'all', label: t('quickPage.anyLanguage') }, { value: 'ar', label: t('inbox.quick.langAr') }, { value: 'en', label: t('inbox.quick.langEn') }]" />
        <UiSelect v-model="sort" class="min-w-0 flex-1 md:w-44 md:flex-none" :label="t('quickPage.sort')" hide-label :options="(['used', 'recent', 'name'] as const).map((s) => ({ value: s, label: t(`quickPage.sorts.${s}`) }))" />
      </div>
      <SettingsTable card :caption="t('inbox.quick.title')" :columns="columns" :rows="shown" :stack-below="700" clickable :current="editing?.id" :loading="quick.loading.value && !all.length" :skeleton-rows="5" @row-click="open($event)">
        <template #cell-shortcut="{ row }"><button type="button" class="relative font-medium hit-44 hover:text-indigo" dir="ltr" data-quick-reply @click="open(row)">/{{ row.shortcut }}</button></template>
        <template #cell-title="{ row }"><bdi>{{ row.title }}</bdi></template>
        <template #cell-text="{ row }"><span class="line-clamp-1 break-all text-muted" dir="auto">{{ text(row) }}</span></template>
        <template #cell-in="{ row }"><span class="whitespace-nowrap" dir="ltr">{{ [row.body_ar ? 'AR' : '', row.body_en ? 'EN' : ''].filter(Boolean).join(' · ') }}</span></template>
        <template #cell-used="{ row }">{{ formatNumber(row.usage_count, locale) }}</template>
        <template #cell-last="{ row }"><span class="whitespace-nowrap">{{ row.last_used_at ? when(row.last_used_at) : t('quickPage.never') }}</span></template>
        <template #cell-who="{ row }"><UiChip>{{ t(row.shared ? 'inbox.quick.shared' : 'quickPage.onlyYou') }}</UiChip></template>
        <template #empty><UiEmptyState variant="filtered" compact :title="t('quickPage.noMatch')"><UiButton v-if="filtered" size="sm" variant="secondary" @click="clear">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState></template>
      </SettingsTable>
      <p class="text-caption text-muted">{{ t('quickPage.note', { n: formatNumber(all.length, locale), max: MAX }) }}</p>
    </template>
    <template v-if="editing !== undefined" #aside>
      <UiEndPanel :key="editing?.id ?? 'new'" :title="editing?.title ?? t('inbox.quick.new')" :subtitle="subtitle" @close="open(undefined)">
        <UiAlert v-if="!editable" tone="info">{{ t('quickPage.teamOnly') }}</UiAlert>
        <SettingsCard :title="t('quickPage.one')" :level="3" padded>
          <form id="quick-reply" novalidate @submit.prevent="save">
            <fieldset :disabled="!editable" class="flex flex-col gap-3">
              <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
              <UiInput v-model="form.title" :label="t('inbox.quick.form.title')" :placeholder="t('inbox.quick.form.titlePlaceholder')" :error="errors.title" dir="auto" maxlength="100" required />
              <UiInput v-model="form.shortcut" :label="t('inbox.quick.form.shortcut')" prefix="/" dir="ltr" :hint="t('inbox.quick.form.shortcutHint')" :error="errors.shortcut" maxlength="33" required />
              <UiTextarea v-model="form.body_ar" :label="t('inbox.quick.form.bodyAr')" :rows="4" :maxlength="4096" dir="rtl" :error="errors.body" />
              <UiTextarea v-model="form.body_en" :label="t('inbox.quick.form.bodyEn')" :rows="4" :maxlength="4096" dir="ltr" />
              <UiSwitch v-if="canShare" v-model="form.shared" :label="t('inbox.quick.form.shared')" :description="t('inbox.quick.form.sharedHint')" />
            </fieldset>
          </form>
        </SettingsCard>
        <SettingsCard :title="t('quickPage.values')" :level="3" padded>
          <ul class="flex flex-col gap-2 text-caption">
            <li v-for="v in VARIABLES" :key="v" class="flex flex-wrap items-baseline justify-between gap-x-3"><code class="rounded-sm bg-surface-sunken px-1 font-medium" dir="ltr">{{ `\{\{${v}\}\}` }}</code><span class="text-muted">{{ t(`inbox.quick.vars.${v}`) }}</span></li>
          </ul>
        </SettingsCard>
        <template v-if="editable" #footer>
          <UiButton size="sm" type="submit" form="quick-reply" :disabled="!!editing && !dirty" :loading="saving">{{ t('inbox.quick.save') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="saving" @click="open(undefined)">{{ t('ui.cancel') }}</UiButton>
          <UiButton v-if="editing" class="ms-auto" size="sm" variant="danger-quiet" @click="remove(editing)">{{ t('inbox.quick.delete') }}</UiButton>
        </template>
      </UiEndPanel>
    </template>
  </SettingsFrame>
</template>
