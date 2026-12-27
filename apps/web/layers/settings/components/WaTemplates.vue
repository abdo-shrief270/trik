<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'
import { TEMPLATE_STATUSES, draftFromTemplate, isDraft, isLocked, previewTemplate, statusKey, suggestionText, templateStatusTone, type EditorSide, type ManagedTemplate } from '../utils/whatsappTemplates'

/**
 * S9, the template manager (#52): the list (the workspace's own, then the ready ones) beside the editor from 1200 px;
 * on narrower screens the list, or the editor of the one that is open.
 * Every template of the workspace's numbers with its status, WhatsApp's reason and a suggested fix when one was
 * rejected, and the editor (?template=new or an id) to write, send, edit and send again, or delete.
 */
const props = defineProps<{ numbers: WaNumber[] }>()
const emit = defineEmits<{ count: [number] }>()
const side = defineModel<EditorSide | null>('side', { default: null })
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
async function load(quiet = false) {
  const mine = ++asked
  if (!quiet) loading.value = true
  if (!quiet) error.value = null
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
    if (mine === asked) {
      items.value = all
      if (number.value === 'all' && status.value === 'all') emit('count', all.length)
    }
  } catch (e) {
    if (mine === asked && !quiet) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === asked) loading.value = false
  }
}
onMounted(() => load())
watch([number, status], () => load())
// WhatsApp decided: the status and its reason show by themselves (an editor that is open keeps what is in it)
useLive('templates', () => load(!loading.value))

const numberOf = (id: string) => props.numbers.find((n) => n.id === id) ?? null
const numberOptions = computed(() => [{ value: 'all', label: t('whatsapp.manager.allNumbers') }, ...props.numbers.map((n) => ({ value: n.id ?? '', label: numberName(n) }))])
const statusOptions = computed(() => [{ value: 'all', label: t('whatsapp.manager.allStatuses') }, ...TEMPLATE_STATUSES.filter((s) => s !== 'flagged' && s !== 'in_appeal').map((s) => ({ value: s, label: t(`whatsapp.manager.status.${s}`) }))])
const search = ref('')
const showAll = ref(false)
const shown = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return items.value.filter((x) => !q || `${x.name} ${x.body}`.toLocaleLowerCase().includes(q))
})
const listed = computed(() => (showAll.value || search.value ? shown.value : shown.value.slice(0, 8)))

// ---- the editor (?template=new | id)
const editor = useTemplateRef<{ dirty: boolean }>('editor')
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
async function open(id: string | null) {
  // the editor's own text: another template (or none) would replace it
  if (editor.value?.dirty && id !== editingId.value && !(await confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' }))) return
  await router.replace({ query: { ...route.query, tab: 'templates', template: id ?? undefined } })
}
watch(editingId, (id) => { if (!id) side.value = null })
async function saved(tpl: ManagedTemplate, submitted: boolean) {
  toast.success(t(!submitted ? 'whatsapp.manager.savedDraft' : tpl.status === 'approved' ? 'whatsapp.manager.approvedNow' : 'whatsapp.templates.submitted'))
  await router.replace({ query: { ...route.query, template: undefined } })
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
    if (editingId.value === tpl.id) await router.replace({ query: { ...route.query, template: undefined } })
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
  <div class="grid items-start gap-4 desk:grid-cols-[20rem_minmax(0,1fr)]">
    <section class="min-w-0 overflow-hidden rounded-card border border-line bg-surface" :class="editingId ? 'max-desk:hidden' : ''" :aria-label="t('whatsapp.templates.title')">
      <div class="flex flex-col gap-2 border-b border-line p-3.5">
        <UiSearchField v-model="search" class="w-full" :label="t('settingsUi.whatsapp.searchTemplates')" :placeholder="t('settingsUi.whatsapp.searchTemplates')" />
        <div class="grid grid-cols-2 gap-2">
          <UiSelect v-if="numbers.length > 1" v-model="number" :label="t('whatsapp.templates.number')" hide-label :options="numberOptions" />
          <UiSelect v-model="status" :label="t('whatsapp.manager.statusFilter')" hide-label :options="statusOptions" />
        </div>
      </div>
      <h3 class="flex items-center justify-between px-3.5 pt-3 pb-1 text-caption font-semibold text-muted">{{ t('settingsUi.whatsapp.mine') }}<span class="font-normal">{{ formatNumber(shown.length, locale) }}</span></h3>
      <div v-if="loading && !items.length" class="p-3.5"><UiSkeletonRows shape="lines" :rows="5" /></div>
      <UiErrorState v-else-if="error" compact :message="t(error.code === 'templates-unavailable' ? 'whatsapp.templates.loadFailed' : problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
      <UiEmptyState v-else-if="!shown.length && (status !== 'all' || number !== 'all' || search)" compact variant="filtered" :title="t('whatsapp.manager.noneFiltered')">
        <UiButton variant="secondary" size="sm" @click="status = 'all'; number = 'all'; search = ''">{{ t('ui.filters.clear') }}</UiButton>
      </UiEmptyState>
      <UiEmptyState v-else-if="!shown.length" compact icon="note" :title="t('whatsapp.manager.noneTitle')" :body="t('whatsapp.manager.noneBody')" />
      <ul v-else>
        <li v-for="tpl in listed" :key="tpl.id" class="relative border-t border-line-soft first:border-0" :data-template="tpl.id" :data-status="tpl.status">
          <component
            :is="isLocked(tpl) || !canEdit ? 'div' : 'button'" :type="isLocked(tpl) || !canEdit ? undefined : 'button'" class="block w-full border-s-3 px-3.5 py-2.5 text-start"
            :class="[editingId === tpl.id ? 'border-indigo bg-surface-selected' : 'border-transparent', isLocked(tpl) || !canEdit ? '' : 'hover:bg-surface-hover']"
            :aria-current="editingId === tpl.id ? 'true' : undefined" data-edit-template @click="!isLocked(tpl) && canEdit && open(tpl.id)"
          >
            <span class="flex items-start justify-between gap-2">
              <span class="min-w-0 truncate font-medium" dir="ltr">{{ tpl.name }}</span>
              <UiChip class="shrink-0" :tone="CHIP[templateStatusTone(tpl.status)] ?? 'mute'">{{ t(`whatsapp.manager.status.${statusKey(tpl.status)}`) }}</UiChip>
            </span>
            <span class="block truncate text-caption text-muted">{{ t(`whatsapp.manager.categoryShort.${tpl.category}`) }} · <span dir="ltr">{{ tpl.language }}</span><template v-if="numbers.length > 1 && numberOf(tpl.number_id)"> · <bdi>{{ numberName(numberOf(tpl.number_id)!) }}</bdi></template><template v-if="when(tpl)"> · {{ when(tpl) }}</template></span>
            <span class="mt-0.5 line-clamp-1 text-caption" :dir="previewTemplate(draftFromTemplate(tpl)).dir">{{ tpl.body }}</span>
          </component>
          <p v-if="tpl.status === 'rejected' && (tpl.rejection?.reason || suggestionText(tpl, locale))" class="mx-3.5 mb-2.5 rounded-control bg-danger-bg px-2.5 py-1.5 text-caption text-danger" data-rejection>
            <span v-if="tpl.rejection?.reason" class="block font-medium">{{ t('whatsapp.manager.rejected.reason') }} <span dir="ltr">{{ tpl.rejection.reason }}</span></span>
            <span v-if="suggestionText(tpl, locale)" class="block" dir="auto">{{ t('whatsapp.manager.rejected.fix') }} {{ suggestionText(tpl, locale) }}</span>
          </p>
          <p v-else-if="tpl.status === 'paused' || tpl.status === 'disabled' || tpl.status === 'flagged'" class="mx-3.5 mb-2.5 rounded-control bg-warning-bg px-2.5 py-1.5 text-caption text-warning">{{ t(`whatsapp.manager.statusNote.${tpl.status}`) }}</p>
          <div v-if="canEdit && (isDraft(tpl) || isLocked(tpl))" class="flex gap-1 px-3.5 pb-2.5">
            <UiButton v-if="isDraft(tpl)" size="sm" variant="secondary" :loading="busy === tpl.id" @click="submit(tpl)">{{ t('whatsapp.templates.submit') }}</UiButton>
            <UiButton icon="trash" variant="ghost" size="sm" :disabled="busy === tpl.id" :label="t('whatsapp.templates.delete', { name: tpl.name })" data-delete-template @click="remove(tpl)" />
          </div>
        </li>
        <li v-if="shown.length > listed.length" class="border-t border-line-soft px-3.5 py-2"><button type="button" class="relative text-caption text-indigo hit-44 hover:underline" @click="showAll = true">{{ t('settingsUi.showAll', { n: formatNumber(shown.length, locale) }) }}</button></li>
      </ul>
      <WaTemplateLibrary :numbers="numbers" @used="(id) => { void load(); void open(id) }" />
    </section>

    <div class="min-w-0" :class="editingId ? '' : 'max-desk:hidden'">
      <UiErrorState v-if="editingId && editorMissing" :message="t('whatsapp.manager.missing')" no-retry><UiButton variant="secondary" @click="open(null)">{{ t('whatsapp.manager.back') }}</UiButton></UiErrorState>
      <UiSkeleton v-else-if="editingId && !editorReady" class="h-96 w-full !rounded-card" />
      <WaTemplateEditor v-else-if="editingId" :key="editingId" ref="editor" :template="editing" :numbers="numbers" :number-id="number === 'all' ? '' : number" @saved="saved" @cancel="open(null)" @remove="remove" @side="side = $event" />
      <UiEmptyState v-else icon="note" centered :title="t('settingsUi.whatsapp.pick')" :body="t('settingsUi.whatsapp.pickBody')">
        <UiButton v-if="canEdit" @click="open('new')"><UiIcon name="plus" :size="16" />{{ t('whatsapp.templates.new') }}</UiButton>
      </UiEmptyState>
    </div>
  </div>
</template>
