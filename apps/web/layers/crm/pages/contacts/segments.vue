<script setup lang="ts">
import type { components } from '~/types/api'
import { isolate } from '../../../inbox/utils/bidi'
import { idempotencyKeeper } from '../../../inbox/utils/templates'
import {
  ATTRIBUTE, FIELDS, MAX_LEVELS, MAX_RULES, MAX_SEGMENTS, SEGMENT_EDITOR, addTo, definitionKey, draftProblems, editNode, fieldKey, fromDefinition, isGroup, levelsOf, newGroup, newRule, rulesOf, toDefinition, withField,
  type DraftGroup, type Segment, type SegmentEditor,
} from '../../utils/segments'

/**
 * Segments (W13; #75, #124): saved groups of customers that keep themselves up to date. The list, the rule builder, and
 * who matches now (counted as the rules change). `?s=<id>` opens one, `?s=new` starts one.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const wide = useBreakpoint('md')
const { defs, failed: fieldsFailed, reload: reloadDefs } = useContactAttributes()
const { segments, loaded, pending, error, put, drop, reload } = useCustomerSegments()
/** The custom fields are here (or could not be read): a rule about one means nothing before that. */
const fieldsRead = ref(false)
watch(() => session.workspaceId, async (id) => {
  fieldsRead.value = false
  await reloadDefs()
  if (id === session.workspaceId) fieldsRead.value = true
}, { immediate: true })
useHead({ title: () => `${t('crm.segments.title')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.segments.view'))
const mayManage = computed(() => can('contacts.segments.manage') && !session.suspended)
const num = (n: number) => formatNumber(n, locale.value)
const waiting = useDelayedLoading(() => pending.value)
/** Neither the list nor the custom fields may be missing: a rule about a field nobody could read must not look deleted. */
const broken = computed(() => (error.value && !loaded.value ? error.value : fieldsFailed.value && fieldsFailed.value.status !== 404 ? fieldsFailed.value : null))
const retry = () => { void reloadDefs(); if (error.value) void reload() }

const find = ref('')
const shown = computed(() => {
  const q = find.value.trim().toLowerCase()
  return q ? segments.value.filter((s) => `${s.name} ${s.description ?? ''}`.toLowerCase().includes(q)) : segments.value
})

// ---- the one that is open -----------------------------------------------------------------------------------------------
const asked = computed(() => (typeof route.query.s === 'string' ? route.query.s : null))
const saved = ref<Segment | null>(null)
const name = ref('')
const description = ref('')
const draft = ref<DraftGroup>(newGroup('all'))
const editing = ref(false)
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const keys = idempotencyKeeper()

const { currency, currencyKnown, currencyFailed, refresh: readCurrency } = useWorkspaceSettings()
const cleanKey = computed(() => (saved.value ? definitionKey(saved.value.definition) : ''))
const problems = computed(() => draftProblems(draft.value, defs.value, currency.value))
const ready = computed(() => !Object.keys(problems.value).length && rulesOf(draft.value).length <= MAX_RULES)
const definition = computed(() => (ready.value ? toDefinition(draft.value, defs.value, currency.value) : null))
const dirty = computed(() => {
  if (!editing.value) return false
  if (!saved.value) return !!name.value.trim() || !!description.value.trim() || draft.value.rules.length > 0
  return name.value.trim() !== saved.value.name || description.value.trim() !== (saved.value.description ?? '') || !definition.value || definitionKey(definition.value) !== cleanKey.value
})
function open(s: Segment | null) {
  saved.value = s
  name.value = s?.name ?? ''
  description.value = s?.description ?? ''
  draft.value = s ? fromDefinition(s.definition, currency.value) : newGroup('all')
  attempted.value = false
  failure.value = ''
  editing.value = true
}
/** The page follows the address: the asked one, else the first on a desktop, else (a phone, or none yet) nothing. */
watch([asked, loaded, segments, fieldsRead, currencyKnown], () => {
  if (!loaded.value || !fieldsRead.value || !currencyKnown.value || saving.value) return // a save moves the address and the list itself
  if (asked.value === 'new') { if (!editing.value || saved.value) open(null); return }
  const found = segments.value.find((s) => s.id === asked.value) ?? segments.value[0] ?? null
  if (!found) { editing.value = false; saved.value = null; return }
  if (!editing.value || saved.value?.id !== found.id) open(found)
}, { immediate: true })
const leaveOk = () => !dirty.value || confirm({ title: t('crm.segments.leaveTitle'), body: t('crm.segments.leaveBody'), confirmLabel: t('ui.discard'), tone: 'danger' })
// another workspace: its segments, its tags and its fields. A draft of the first one makes no sense there.
watch(() => session.workspaceId, () => { editing.value = false; saved.value = null })
/** The page changes its own address (after it asked, or after a save): that needs no question. */
let own = false
async function address(s: string | undefined) {
  own = true
  try { await router.replace({ query: { ...route.query, s } }) } finally { own = false }
}
async function go(s: string) {
  if (saving.value) return
  if (s === (saved.value?.id ?? (editing.value ? 'new' : ''))) return
  if (!(await leaveOk())) return
  editing.value = false
  await address(s)
}
const guard = (e: BeforeUnloadEvent) => { if (dirty.value) e.preventDefault() }
onMounted(() => window.addEventListener('beforeunload', guard))
onBeforeUnmount(() => window.removeEventListener('beforeunload', guard))
onBeforeRouteLeave(async () => (await leaveOk()) || false)
// "Segments" in the side panel, or Back: the same page with another address
onBeforeRouteUpdate(async (to, from) => {
  if (own || to.query.s === from.query.s) return
  if (!(await leaveOk())) return false
  editing.value = false
})
function discard() {
  if (saved.value) open(saved.value)
  else { editing.value = false; void address(undefined) }
}

// ---- the rules ------------------------------------------------------------------------------------------------------------
const full = computed(() => rulesOf(draft.value).length >= MAX_RULES)
const editor = reactive({
  readonly: computed(() => !mayManage.value),
  full,
  problems,
  attributes: defs,
  setMatch: (id: string, match: 'all' | 'any') => (draft.value = editNode(draft.value, id, (n) => (isGroup(n) ? { ...n, match } : n))),
  change: (id: string, patch: object) => (draft.value = editNode(draft.value, id, (n) => (isGroup(n) ? n : { ...n, ...patch }))),
  setField: (id: string, field: string) => (draft.value = editNode(draft.value, id, (n) => (isGroup(n) ? n : withField(n, field, defs.value)))),
  remove: (id: string) => (draft.value = editNode(draft.value, id, () => null)),
  addRule: (groupId: string, field = 'consent.marketing') => (draft.value = addTo(draft.value, groupId, newRule(field, defs.value))),
  addGroup: (groupId: string) => (draft.value = addTo(draft.value, groupId, newGroup(draft.value.match === 'any' ? 'all' : 'any', [newRule('tier', defs.value)]))),
}) as unknown as SegmentEditor
provide(SEGMENT_EDITOR, editor)
const about = computed(() => (['customer', 'orders', 'messaging'] as const).map((group) => ({
  group,
  fields: [
    ...FIELDS.filter((f) => f.group === group).map((f) => ({ field: f.field, label: t(`crm.segments.field.${fieldKey(f.field)}`) })),
    ...(group === 'customer' ? defs.value.map((d) => ({ field: `${ATTRIBUTE}${d.key}`, label: d.label })) : []),
  ],
})))

// ---- who matches now ------------------------------------------------------------------------------------------------------
// Counted once typing pauses: the API counts for a person at most 30 times a minute.
const count = ref<number | null>(null)
const sample = ref<components['schemas']['CrmCustomer'][]>([])
const counting = ref(false)
const countFailure = ref('')
let run = 0
let timer: ReturnType<typeof setTimeout> | undefined
let last: string | null = null
async function countNow() {
  const def = definition.value
  if (!def || !editing.value) return
  const mine = ++run
  counting.value = true
  countFailure.value = ''
  try {
    const data = (await call(useApi().POST('/crm/segments/preview', { params: inWorkspace(), body: { definition: def } }))).data
    if (mine !== run) return
    count.value = data.count
    sample.value = data.sample
  } catch (e) {
    if (mine !== run) return
    count.value = null
    sample.value = []
    countFailure.value = message(e)
  } finally {
    if (mine === run) counting.value = false
  }
}
watch(() => (editing.value && definition.value ? [saved.value?.id ?? 'new', definitionKey(definition.value)] as const : null), (now, before) => {
  if (now && before && now[0] === before[0] && now[1] === before[1]) return
  clearTimeout(timer)
  run++ // an answer for the rules as they were is dropped
  counting.value = false
  if (!now) return
  const opened = now[0] !== last // another segment is counted at once, a changed rule when typing pauses
  last = now[0]
  if (opened) { count.value = null; sample.value = [] }
  counting.value = true
  timer = setTimeout(countNow, opened ? 0 : 900)
}, { immediate: true })
onBeforeUnmount(() => clearTimeout(timer))

function message(e: unknown): string {
  if (!(e instanceof ApiError)) return t('errors.generic')
  if (['segment-name-taken', 'segment-limit', 'segment-timeout'].includes(e.code)) return t(`crm.segments.errors.${e.code}`)
  if (e.status === 429) return t('crm.segments.errors.slow')
  return e.status === 422 ? t('crm.segments.errors.invalid') : t(problemMessageKey(e.problem))
}
const nameError = computed(() => (!attempted.value ? undefined : !name.value.trim() ? t('forms.required') : [...name.value.trim()].length > 80 ? t('forms.tooLong') : undefined))
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (saving.value) return
  if (nameError.value) return void focusFirstInvalid(document.getElementById('segment-form') ?? document)
  if (!definition.value) return void (failure.value = t('crm.segments.finish'))
  const body = { name: name.value.trim(), description: description.value.trim() || null, definition: definition.value }
  const workspace = session.workspaceId
  saving.value = true
  try {
    const before = saved.value
    const data = before
      ? (await call(useApi().PATCH('/crm/segments/{segment}', { params: { ...inWorkspace(), path: { segment: before.id } }, body }))).data
      : (await call(useApi().POST('/crm/segments', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
    keys.reset()
    if (workspace !== session.workspaceId) return
    open(data)
    put(data)
    if (asked.value !== data.id) await address(data.id)
    await nextTick()
    toast.success(t('crm.segments.saved'))
  } catch (e) {
    failure.value = message(e)
  } finally {
    saving.value = false
  }
}
async function duplicate() {
  if (saving.value) return
  const copy = { name: t('crm.segments.copyOf', { name: name.value }), description: description.value, rules: draft.value }
  if (!(await leaveOk())) return
  open(null)
  name.value = [...copy.name].slice(0, 80).join('')
  description.value = copy.description
  draft.value = copy.rules
  await address('new')
}
async function remove() {
  const s = saved.value
  if (!s || saving.value || !(await confirm({ title: t('crm.segments.deleteTitle', { name: isolate(s.name) }), body: t('crm.segments.deleteBody'), confirmLabel: t('crm.segments.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/crm/segments/{segment}', { params: { ...inWorkspace(), path: { segment: s.id } } }))
    if (saved.value?.id === s.id) {
      editing.value = false
      saved.value = null
    }
    drop(s.id)
    if (asked.value === s.id) await address(undefined)
    toast.success(t('crm.segments.deleted'))
  } catch (e) {
    toast.error(message(e))
  }
}
const atLimit = computed(() => segments.value.length >= MAX_SEGMENTS)
const matches = computed(() => ({ count: count.value, sample: sample.value, counting: counting.value, failure: countFailure.value, saved: saved.value, dirty: dirty.value, blocked: !ready.value }))
</script>

<template>
  <UiFrame :side-label="t('customers.menu')" :aside-label="t('crm.segments.matches')">
    <template #side><CustomersSide current="segments" /></template>
    <template #topbar>
      <h1 class="min-w-0 truncate font-display text-h1 font-bold tracking-[-0.01em]">{{ t('crm.segments.title') }}</h1>
      <span v-if="loaded" class="text-caption text-muted tabular-nums">{{ t('crm.segments.of', { n: num(segments.length), max: num(MAX_SEGMENTS) }) }}</span>
      <div class="ms-auto flex flex-wrap items-center gap-2">
        <span v-if="editing && dirty && mayManage" class="text-caption text-warning max-md:hidden">{{ t('crm.segments.unsaved') }}</span>
        <template v-if="editing && mayManage">
          <UiButton v-if="saved && !atLimit" icon="copy" size="sm" variant="secondary" :label="t('crm.segments.duplicate')" @click="duplicate" />
          <UiButton v-if="saved" icon="trash" size="sm" variant="secondary" :label="t('crm.segments.delete')" @click="remove" />
          <template v-if="wide">
            <UiButton v-if="dirty" size="sm" variant="secondary" :disabled="saving" @click="discard">{{ t('ui.discard') }}</UiButton>
            <UiButton size="sm" :loading="saving" :disabled="!dirty" data-save-segment @click="save">{{ t('crm.segments.save') }}</UiButton>
          </template>
        </template>
        <UiButton v-if="mayManage" size="sm" variant="secondary" :disabled="atLimit" :title="atLimit ? t('crm.segments.errors.segment-limit') : undefined" data-new-segment @click="go('new')"><UiIcon name="plus" :size="14" />{{ t('crm.segments.new') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('crm.segments.denied')" :body="t('crm.denied')" />
    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <UiErrorState v-else-if="broken" centered class="m-auto" :message="t(problemMessageKey(broken.problem))" :request-id="broken.problem.requestId" support-to="/support" @retry="retry" />
    <UiErrorState v-else-if="currencyFailed" centered class="m-auto" :message="t('errors.currency-unread')" support-to="/support" @retry="readCurrency()" />
    <UiSkeletonRows v-else-if="!loaded || !fieldsRead || !currencyKnown" v-show="waiting" class="p-4" shape="list" :rows="8" />
    <UiEmptyState v-else-if="!segments.length && !editing" class="m-auto" centered icon="filter" :title="t('crm.segments.emptyTitle')" :body="t('crm.segments.emptyBody')">
      <UiButton v-if="mayManage" size="sm" @click="go('new')"><UiIcon name="plus" :size="14" />{{ t('crm.segments.newOne') }}</UiButton>
    </UiEmptyState>

    <div v-else class="flex min-h-0 flex-1 max-lg:flex-col lg:overflow-hidden">
      <!-- the list: a column from lg, chips in a row above the rules below it -->
      <section class="flex shrink-0 flex-col border-line lg:w-66 lg:overflow-hidden lg:border-e max-lg:border-b" :aria-label="t('crm.segments.list')">
        <div v-if="segments.length > 5" class="px-3 pt-3 pb-2 max-lg:px-gutter"><UiSearchField v-model="find" :label="t('crm.segments.find')" :placeholder="t('crm.segments.find')" /></div>
        <ul class="relative lg:min-h-0 lg:flex-1 lg:overflow-y-auto max-lg:flex max-lg:gap-2 max-lg:overflow-x-auto max-lg:px-gutter max-lg:py-3">
          <li v-for="s in shown" :key="s.id" class="max-lg:shrink-0">
            <button
              type="button"
              :aria-current="saved?.id === s.id ? 'true' : undefined"
              class="relative w-full text-start max-lg:min-h-11 max-lg:max-w-64 max-lg:rounded-control max-lg:border max-lg:px-3 lg:border-b lg:border-line-soft lg:px-3.5 lg:py-2.5"
              :class="saved?.id === s.id ? 'bg-surface-selected max-lg:border-indigo lg:before:absolute lg:before:inset-y-0 lg:before:start-0 lg:before:w-[3px] lg:before:bg-indigo' : 'max-lg:border-outline hover:bg-surface-hover'"
              @click="go(s.id)"
            >
              <span class="flex items-baseline gap-2"><span class="min-w-0 flex-1 truncate font-medium"><bdi>{{ s.name }}</bdi></span><span v-if="s.count !== null" class="text-caption tabular-nums lg:font-semibold">{{ num(s.count) }}</span></span>
              <span v-if="s.description" class="block truncate text-caption text-muted max-lg:hidden"><bdi>{{ s.description }}</bdi></span>
            </button>
          </li>
          <li v-if="!shown.length" class="px-3.5 py-3 text-muted">{{ t('crm.segments.noneFound') }}</li>
        </ul>
        <p class="border-t border-line-soft px-3.5 py-2.5 text-caption text-muted max-lg:hidden">{{ t('crm.segments.refresh') }}</p>
      </section>

      <div v-if="editing" class="relative min-w-0 flex-1 lg:overflow-y-auto">
        <form id="segment-form" class="space-y-4 px-gutter py-4" novalidate @submit.prevent="save">
          <SegmentMatches v-if="!wide" v-bind="matches" part="count" @retry="countNow" />
          <div class="grid gap-3 md:grid-cols-2">
            <UiInput v-model="name" :label="t('crm.segments.name')" :error="nameError" :disabled="!mayManage" required dir="auto" maxlength="80" autocomplete="off" />
            <UiInput v-model="description" :label="t('crm.segments.description')" :disabled="!mayManage" dir="auto" maxlength="500" autocomplete="off" />
          </div>
          <div class="rounded-card border border-line p-3 md:p-4">
            <SegmentGroup :group="draft">
              <span class="ms-auto text-caption text-muted">{{ t('crm.segments.used', { n: num(rulesOf(draft).length), max: num(MAX_RULES), level: num(levelsOf(draft)), levels: num(MAX_LEVELS) }) }}</span>
            </SegmentGroup>
          </div>
          <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
          <section v-if="mayManage" class="rounded-card border border-line p-3 md:p-4" :aria-label="t('crm.segments.addAbout')">
            <h2 class="font-semibold">{{ t('crm.segments.addAbout') }}</h2>
            <div v-for="g in about" :key="g.group" class="mt-2.5 flex gap-3 max-md:flex-col max-md:gap-1.5">
              <h3 class="w-20 shrink-0 pt-1 text-caption text-muted">{{ t(`crm.segments.aboutGroup.${g.group}`) }}</h3>
              <div class="flex min-w-0 flex-1 flex-wrap gap-1.5">
                <button v-for="f in g.fields" :key="f.field" type="button" class="relative min-h-7 rounded-pill border border-outline px-2.5 text-caption hover:bg-surface-hover disabled:opacity-55 max-md:min-h-9" :disabled="full" @click="editor.addRule(draft.id, f.field)"><bdi>{{ f.label }}</bdi></button>
              </div>
            </div>
          </section>
          <SegmentMatches v-if="!wide" v-bind="matches" part="people" @retry="countNow" />
        </form>
        <UiBottomBar v-if="mayManage" phone-only :label="t('crm.segments.save')">
          <UiButton v-if="dirty" variant="secondary" size="lg" :disabled="saving" @click="discard">{{ t('ui.discard') }}</UiButton>
          <UiButton size="lg" :loading="saving" :disabled="!dirty" @click="save">{{ t('crm.segments.save') }}</UiButton>
        </UiBottomBar>
      </div>
    </div>

    <template v-if="editing && wide" #aside>
      <div class="px-3.5 py-3.5"><SegmentMatches v-bind="matches" @retry="countNow" /></div>
    </template>
  </UiFrame>
</template>
