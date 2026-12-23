<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'
import { TEMPLATE_STATUSES, draftFromTemplate, isDraft, isLocked, previewTemplate, statusKey, suggestionText, templateStatusTone, type ManagedTemplate } from '../utils/whatsappTemplates'

/**
 * The template manager (#52): every template of the workspace's numbers with its status, WhatsApp's reason and a
 * suggested fix when one was rejected, and the editor (?template=new or an id) to write, send, edit and send again,
 * or delete.
 */
const props = defineProps<{ numbers: WaNumber[] }>()
const emit = defineEmits<{ library: [] }>()
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const canEdit = computed(() => can('whatsapp.templates.manage'))

const number = ref('all')
const status = ref('all')
const items = ref<ManagedTemplate[]>([])
const loading = ref(true)
const error = ref<ApiError | null>(null)
let asked = 0
async function load() {
  const mine = ++asked
  loading.value = true
  error.value = null
  try {
    const all: ManagedTemplate[] = []
    let cursor: string | undefined
    // a workspace has tens of templates, not thousands: read them all (at most 5 pages of 100)
    for (let page = 0; page < 5; page++) {
      const res = await call(useApi().GET('/whatsapp/templates', { params: { ...inWorkspace(), query: { per_page: 100, cursor, number_id: number.value === 'all' ? undefined : number.value, status: status.value === 'all' ? undefined : (status.value as ManagedTemplate['status']) } } }))
      all.push(...(res.data ?? []))
      cursor = res.meta?.next_cursor ?? undefined
      if (!cursor) break
    }
    if (mine === asked) items.value = all
  } catch (e) {
    if (mine === asked) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === asked) loading.value = false
  }
}
onMounted(load)
watch([number, status], load)

const numberOf = (id: string) => props.numbers.find((n) => n.id === id) ?? null
const numberOptions = computed(() => [{ value: 'all', label: t('whatsapp.manager.allNumbers') }, ...props.numbers.map((n) => ({ value: n.id ?? '', label: numberName(n) }))])
const statusChips = computed(() => [{ id: 'all', label: t('whatsapp.manager.allStatuses') }, ...TEMPLATE_STATUSES.filter((s) => s !== 'flagged' && s !== 'in_appeal').map((s) => ({ id: s, label: t(`whatsapp.manager.status.${s}`) }))])
const statusModel = computed({ get: () => status.value, set: (v: string | string[] | undefined) => (status.value = typeof v === 'string' ? v : 'all') })

// ---- the editor (?template=new | id)
const editingId = computed(() => (typeof route.query.template === 'string' && route.query.template ? route.query.template : null))
const editing = ref<ManagedTemplate | null>(null)
const editorReady = ref(false)
const editorMissing = ref(false)
watch(editingId, async (id) => {
  editorReady.value = false
  editorMissing.value = false
  editing.value = null
  if (!id) return
  if (id !== 'new') {
    try {
      editing.value = items.value.find((x) => x.id === id) ?? (await call(useApi().GET('/whatsapp/templates/{template}', { params: { ...inWorkspace(), path: { template: id } } }))).data
    } catch {
      editorMissing.value = true
      return
    }
  }
  editorReady.value = true
}, { immediate: true })
const open = (id: string | null) => router.replace({ query: { ...route.query, template: id ?? undefined } })
async function saved(tpl: ManagedTemplate, submitted: boolean) {
  toast.success(t(!submitted ? 'whatsapp.manager.savedDraft' : tpl.status === 'approved' ? 'whatsapp.manager.approvedNow' : 'whatsapp.templates.submitted'))
  await open(null)
  void load()
}

// ---- row actions
const busy = ref<string | null>(null)
const ERRORS = new Set(['template-exists', 'template-not-editable', 'template-edit-unsupported', 'template-refused', 'templates-unavailable', 'number-disconnected', 'capability-unsupported', 'template-invalid'])
const explain = (e: unknown) => t(e instanceof ApiError && ERRORS.has(e.code) ? `whatsapp.manager.errors.${e.code}` : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
async function submit(tpl: ManagedTemplate) {
  busy.value = tpl.id
  try {
    const { data } = await call(useApi().POST('/whatsapp/templates/{template}/submit', { params: { ...inWorkspaceOnce(), path: { template: tpl.id } } }))
    toast.success(t(data.status === 'approved' ? 'whatsapp.manager.approvedNow' : 'whatsapp.templates.submitted'))
    void load()
  } catch (e) {
    // WhatsApp would refuse it: the editor shows what and where
    if (e instanceof ApiError && e.code === 'template-invalid') void open(tpl.id)
    toast.error(explain(e))
  } finally {
    busy.value = null
  }
}
async function remove(tpl: ManagedTemplate) {
  if (!(await confirm({ title: t('whatsapp.manager.deleteTitle', { name: tpl.name }), body: t(isDraft(tpl) ? 'whatsapp.manager.deleteDraft' : 'whatsapp.manager.deleteSent'), confirmLabel: t('whatsapp.manager.delete'), tone: 'danger' }))) return
  busy.value = tpl.id
  try {
    await call(useApi().DELETE('/whatsapp/templates/{template}', { params: { ...inWorkspaceOnce(), path: { template: tpl.id } } }))
    toast.success(t('whatsapp.manager.deleted'))
    void load()
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = null
  }
}
const when = (tpl: ManagedTemplate) => {
  const at = tpl.status_changed_at ?? tpl.submitted_at ?? tpl.updated_at ?? tpl.created_at
  return at ? relativeTime(at, locale.value) : ''
}
</script>

<template>
  <div>
    <template v-if="editingId">
      <UiErrorState v-if="editorMissing" :message="t('whatsapp.manager.missing')" no-retry>
        <UiButton variant="secondary" @click="open(null)">{{ t('whatsapp.manager.back') }}</UiButton>
      </UiErrorState>
      <UiSkeleton v-else-if="!editorReady" class="h-96 w-full !rounded-card" />
      <WaTemplateEditor v-else :key="editingId" :template="editing" :numbers="numbers" :number-id="number === 'all' ? '' : number" @saved="saved" @cancel="open(null)" />
    </template>

    <section v-else aria-labelledby="wa-templates-title">
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 max-w-xl">
          <h3 id="wa-templates-title" class="flex items-center gap-1 text-title font-bold">
            {{ t('whatsapp.templates.title') }}
            <UiHelp :title="t('help.templateStatus.title')" :text="t('help.templateStatus.body')" :href="helpUrl('template-status', locale)" />
          </h3>
          <p class="mt-1 text-body text-muted">{{ t('whatsapp.templates.sub') }}</p>
        </div>
        <div v-if="canEdit" class="flex flex-wrap gap-2">
          <UiButton variant="secondary" @click="emit('library')">{{ t('whatsapp.manager.fromLibrary') }}</UiButton>
          <UiButton data-new-template @click="open('new')"><UiIcon name="plus" :size="16" />{{ t('whatsapp.templates.new') }}</UiButton>
        </div>
      </header>

      <div class="mt-4 flex flex-wrap items-end gap-x-4 gap-y-3">
        <UiSelect v-if="numbers.length > 1" v-model="number" class="w-full sm:w-56" :label="t('whatsapp.templates.number')" :options="numberOptions" />
        <UiFilterChips v-model="statusModel" class="min-w-0 flex-1" :label="t('whatsapp.manager.statusFilter')" :chips="statusChips" />
      </div>

      <div v-if="loading && !items.length" class="mt-4 space-y-3"><UiSkeleton v-for="n in 3" :key="n" class="h-24 w-full !rounded-card" /></div>
      <UiErrorState v-else-if="error" class="mt-4" :message="t(error.code === 'templates-unavailable' ? 'whatsapp.templates.loadFailed' : problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
      <UiCard v-else-if="!items.length" class="mt-4">
        <UiEmptyState v-if="status !== 'all' || number !== 'all'" variant="filtered" :title="t('whatsapp.manager.noneFiltered')">
          <UiButton variant="secondary" size="sm" @click="status = 'all'; number = 'all'">{{ t('ui.filters.clear') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else variant="first-run" icon="note" :title="t('whatsapp.manager.noneTitle')" :body="t('whatsapp.manager.noneBody')" :learn-more-href="helpUrl('message-templates', locale)">
          <UiButton v-if="canEdit" @click="emit('library')">{{ t('whatsapp.manager.fromLibrary') }}</UiButton>
        </UiEmptyState>
      </UiCard>
      <ul v-else class="mt-4 space-y-3">
        <li v-for="tpl in items" :key="tpl.id" class="rounded-card border border-line bg-surface px-4 py-3.5 sm:px-5" :data-template="tpl.id" :data-status="tpl.status">
          <div class="flex flex-wrap items-start gap-x-3 gap-y-2">
            <div class="min-w-0 flex-1 basis-60">
              <p class="flex flex-wrap items-center gap-2">
                <span class="font-semibold break-all" dir="ltr">{{ tpl.name }}</span>
                <UiBadge :tone="templateStatusTone(tpl.status)">{{ t(`whatsapp.manager.status.${statusKey(tpl.status)}`) }}</UiBadge>
                <UiBadge v-if="tpl.test_number" tone="info">{{ t('whatsapp.list.test') }}</UiBadge>
              </p>
              <p class="mt-0.5 text-caption text-muted">
                <span dir="ltr">{{ tpl.language }}</span> · {{ t(`whatsapp.manager.categoryShort.${tpl.category}`) }}
                <template v-if="numbers.length > 1 && numberOf(tpl.number_id)"> · <bdi>{{ numberName(numberOf(tpl.number_id)!) }}</bdi></template>
                <template v-if="when(tpl)"> · {{ when(tpl) }}</template>
              </p>
              <p class="mt-1.5 line-clamp-2 text-body text-muted" :dir="previewTemplate(draftFromTemplate(tpl)).dir">{{ tpl.body }}</p>
            </div>
            <div v-if="canEdit" class="flex flex-wrap items-center gap-1">
              <UiButton v-if="isDraft(tpl)" size="sm" :loading="busy === tpl.id" @click="submit(tpl)">{{ t('whatsapp.templates.submit') }}</UiButton>
              <UiButton v-if="!isLocked(tpl)" variant="ghost" size="sm" :aria-label="t('whatsapp.manager.editOne', { name: tpl.name })" data-edit-template @click="open(tpl.id)">{{ t(isDraft(tpl) ? 'whatsapp.list.edit' : 'whatsapp.manager.editAgain') }}</UiButton>
              <UiButton icon="trash" variant="ghost" size="sm" :disabled="busy === tpl.id" :label="t('whatsapp.templates.delete', { name: tpl.name })" @click="remove(tpl)" />
            </div>
          </div>
          <div v-if="tpl.status === 'rejected' && (tpl.rejection?.reason || suggestionText(tpl, locale))" class="mt-3 rounded-xl bg-danger-bg px-3.5 py-2.5 text-body text-danger" data-rejection>
            <p v-if="tpl.rejection?.reason" class="font-semibold">{{ t('whatsapp.manager.rejected.reason') }} <span dir="ltr" class="font-mono text-sm">{{ tpl.rejection.reason }}</span></p>
            <p v-if="suggestionText(tpl, locale)" class="mt-0.5" dir="auto"><span class="font-semibold">{{ t('whatsapp.manager.rejected.fix') }}</span> {{ suggestionText(tpl, locale) }}</p>
          </div>
          <p v-else-if="tpl.status === 'paused' || tpl.status === 'disabled' || tpl.status === 'flagged'" class="mt-3 rounded-xl bg-warning-bg px-3.5 py-2.5 text-body text-warning">{{ t(`whatsapp.manager.statusNote.${tpl.status}`) }}</p>
        </li>
      </ul>
    </section>
  </div>
</template>
