import type { InjectionKey } from 'vue'
import type { components } from '~/types/api'
import { automationError, blankTrigger, flowIssues, refusedIssues, sends, type AutomationDetail, type Issue } from '../utils/automations'
import { insertStep, moveStep, readFlow, removeStep, sameFlow, updateStep, writeFlow, type Flow, type Slot, type Step, type StepType, type TriggerType } from '../utils/flow'

type Stats = components['schemas']['AutomationStats']

/**
 * One automation in the builder (W40): the draft being edited, what is selected, what still stops it from being
 * published, and the two ways out: "Save draft" (what runs does not change) and "Publish" (a new version, after a
 * question that says what happens to customers). Edits stay on this page until one of the two.
 */
export function useAutomationEditor(id: Ref<string>, onChange: (a: AutomationDetail) => void) {
  const { t } = useI18n()
  const session = useSessionStore()
  const toast = useToast()
  const confirm = useConfirm()
  const { can } = usePermissions()

  const automation = ref<AutomationDetail | null>(null)
  const error = ref<ApiError | null>(null)
  const loading = ref(true)
  const flow = ref<Flow>(readFlow(null))
  const saved = ref<Flow>(readFlow(null))
  const stats = ref<Stats | null>(null)
  /** `trigger`, a step's id, or null. */
  const selected = ref<string | null>(null)
  const refused = ref<Issue[]>([])
  const checked = ref(false)
  const past = shallowRef<Flow[]>([])
  /** What was undone, to put back; a new edit empties it. */
  const future = shallowRef<Flow[]>([])
  const busy = ref<'save' | 'publish' | null>(null)
  const failure = ref<string | null>(null)

  const editable = computed(() => can('automations.automations.manage') && !session.suspended && automation.value?.status !== 'archived')
  const dirty = computed(() => !!automation.value && !sameFlow(flow.value, saved.value))
  const issues = computed(() => [...flowIssues(flow.value), ...refused.value])
  const issuesOf = (at: string) => issues.value.filter((i) => i.at === at)
  const step = computed(() => flow.value.steps.find((s) => s.id === selected.value) ?? null)

  /** The automation as an action answered it: its state and name. What this page read of the draft stays what edits are compared to. */
  function show(a: AutomationDetail) {
    if (a.id !== id.value) return
    automation.value = a
    onChange(a)
  }
  /** The same, and its draft is the one this page now has. */
  function adopt(a: AutomationDetail) {
    show(a)
    saved.value = readFlow(a.definition)
  }
  async function load() {
    const asked = id.value
    loading.value = true
    error.value = null
    automation.value = null
    stats.value = null
    selected.value = null
    refused.value = []
    checked.value = false
    past.value = future.value = []
    failure.value = null
    const at = { params: { ...inWorkspace(), path: { automation: asked } } }
    try {
      const a = (await call(useApi().GET('/automations/{automation}', at))).data
      if (asked !== id.value) return
      adopt(a)
      flow.value = readFlow(a.definition)
      // how many customers reached each step: the flow is complete without it
      if (a.published_version) void call(useApi().GET('/automations/{automation}/stats', at)).then((r) => { if (asked === id.value) stats.value = r.data }).catch(() => {})
    } catch (e) {
      if (asked === id.value) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (asked === id.value) loading.value = false
    }
  }
  watch([id, () => session.workspaceId], ([, ws], before) => {
    if (!before?.[1] || ws === before[1]) return void load()
    // another workspace: this automation can't be saved any more, so there is nothing to ask about on the way out
    flow.value = saved.value
    void navigateTo('/automations')
  }, { immediate: true })

  // ---- edits --------------------------------------------------------------------------------------------------------
  let lastKey = ''
  /** `key`: edits of the same field in a row are one undo step. */
  function change(next: Flow, key = '') {
    if (!editable.value || next === flow.value) return
    if (!key || key !== lastKey) past.value = [...past.value.slice(-49), flow.value]
    lastKey = key
    future.value = []
    flow.value = next
    refused.value = []
    failure.value = null
  }
  function undo() {
    const before = past.value.at(-1)
    if (!before || !editable.value) return
    past.value = past.value.slice(0, -1)
    future.value = [...future.value, flow.value]
    turnTo(before)
  }
  function redo() {
    const next = future.value.at(-1)
    if (!next || !editable.value) return
    future.value = future.value.slice(0, -1)
    past.value = [...past.value, flow.value]
    turnTo(next)
  }
  function turnTo(f: Flow) {
    lastKey = ''
    flow.value = f
    refused.value = []
    if (selected.value !== 'trigger' && !f.steps.some((s) => s.id === selected.value)) selected.value = null
  }
  const setFlow = (patch: Partial<Flow>, key?: string) => change({ ...flow.value, ...patch }, key)
  const setStep = (sid: string, patch: Partial<Step>) => change(updateStep(flow.value, sid, patch), `step:${sid}:${Object.keys(patch).join()}`)
  const setTrigger = (type: TriggerType) => change({ ...flow.value, trigger: blankTrigger(type) })
  function add(slot: Slot, type: StepType): string {
    const r = insertStep(flow.value, slot, type)
    change(r.flow)
    selected.value = r.id
    return r.id
  }
  async function remove(sid: string): Promise<boolean> {
    const r = removeStep(flow.value, sid)
    // one step comes back with Undo; a branch that takes others with it asks first
    if (r.removed.length > 1 && !(await confirm({ title: t('automations.remove.title'), body: t('automations.remove.body', { n: r.removed.length - 1 }, r.removed.length - 1), confirmLabel: t('automations.remove.action'), tone: 'danger' }))) return false
    change(r.flow)
    if (r.removed.includes(selected.value ?? '')) selected.value = null
    // the toast's Undo is for this removal only: gone as soon as something else changes
    const shown = toast.info(t('automations.remove.done'), { action: { label: t('ui.undo'), onClick: () => { if (flow.value === r.flow) undo() } } })
    const stop = watch(flow, () => { toast.dismiss(shown); stop() }, { flush: 'sync' })
    return true
  }
  const move = (sid: string, dir: 'up' | 'down') => change(moveStep(flow.value, sid, dir))

  // ---- saving and publishing ----------------------------------------------------------------------------------------
  function explain(e: unknown, sent: ReturnType<typeof writeFlow>) {
    if (!(e instanceof ApiError)) return void (failure.value = t('errors.generic'))
    failure.value = t(automationError(e.problem))
    if (e.status === 422) {
      refused.value = refusedIssues(e.problem.errors, sent)
      checked.value = true // a draft with an empty step is refused too: every step says what it misses
    }
    // the publisher lacks what a step needs: the step is named
    if (e.code === 'missing-permission' && typeof e.problem.extra?.step === 'string') refused.value = [{ at: e.problem.extra.step, code: 'permission' }]
    const at = refused.value[0]?.at
    if (at && at !== 'flow') selected.value = at
  }
  const path = () => ({ params: { ...inWorkspace(), path: { automation: id.value } } })
  /**
   * The API keeps the last draft it is given, so before giving it ours: is its draft still the one read here? If someone
   * else saved in between, with nothing changed here theirs is shown; with changes here the person decides.
   */
  async function unmoved(): Promise<boolean> {
    const asked = id.value
    const a = (await call(useApi().GET('/automations/{automation}', path()))).data
    if (asked !== id.value) return false
    if (sameFlow(readFlow(a.definition), saved.value)) return true
    if (dirty.value) return confirm({ title: t('automations.conflict.title'), body: t('automations.conflict.body'), confirmLabel: t('automations.conflict.mine'), cancelLabel: t('ui.cancel'), tone: 'danger' })
    adopt(a)
    flow.value = readFlow(a.definition)
    past.value = future.value = []
    selected.value = null
    failure.value = t('automations.conflict.theirs')
    return false
  }
  async function put(): Promise<boolean> {
    const sent = writeFlow(flow.value)
    const asked = id.value
    try {
      if (!(await unmoved())) return false
      const a = (await call(useApi().PATCH('/automations/{automation}', { ...path(), body: { definition: sent } }))).data
      if (asked !== id.value) return false
      adopt(a)
      // what was typed while it was saving is kept, as an unsaved change
      return true
    } catch (e) {
      explain(e, sent)
      return false
    }
  }
  async function save(): Promise<boolean> {
    if (busy.value || !dirty.value) return !dirty.value
    busy.value = 'save'
    failure.value = null
    const ok = await put()
    if (ok) toast.success(t(automation.value?.published_version ? 'automations.toast.savedDraft' : 'automations.toast.saved'))
    busy.value = null
    return ok
  }
  async function publish() {
    checked.value = true
    const a = automation.value
    if (busy.value || !a) return
    if (issues.value.length) {
      const at = issues.value.find((i) => i.at !== 'flow')?.at
      if (at) selected.value = at
      return
    }
    busy.value = 'publish'
    failure.value = null
    try {
      const live = a.status === 'active'
      const ok = await confirm({
        title: t(live ? 'automations.publish.titleLive' : 'automations.publish.title', { name: a.name }),
        body: [t(live ? 'automations.publish.bodyLive' : 'automations.publish.body'), sends(flow.value) ? t('automations.publish.fees') : ''].filter(Boolean).join(' '),
        confirmLabel: t('automations.publish.action'),
      })
      if (!ok || !(dirty.value ? await put() : await unmoved())) return
      const now = (await call(useApi().POST('/automations/{automation}/publish', path()))).data
      if (now.id !== id.value) return
      // what was edited while it was being published stays, as an unsaved change
      adopt(now)
      if (!dirty.value) past.value = future.value = []
      checked.value = false
      toast.success(t('automations.toast.published'))
    } catch (e) {
      explain(e, writeFlow(flow.value))
    } finally {
      busy.value = null
    }
  }
  async function rename(body: { name: string; description: string | null }) {
    show((await call(useApi().PATCH('/automations/{automation}', { ...path(), body }))).data)
  }

  return { automation, error, loading, flow, stats, selected, step, checked, past, future, busy, failure, editable, dirty, issues, issuesOf, load, show, undo, redo, setFlow, setStep, setTrigger, add, remove, move, save, publish, rename }
}

export type AutomationEditor = ReturnType<typeof useAutomationEditor>
export const AUTOMATION_EDITOR: InjectionKey<AutomationEditor> = Symbol('automation-editor')
export const useAutomationEditorContext = () => inject(AUTOMATION_EDITOR)!
