/**
 * An automation's steps as the builder edits them (W40). Pure, tested in tests/unit/flow.spec.ts.
 *
 * The API stores a list: a step goes on to `next`, or to the one after it in the list; a branch goes to `then` or `else`;
 * `stop` and `handoff` end the run (apps/api/modules/Automations, Domain\Definition). The builder needs every edge written
 * out, so `readFlow` makes them explicit and `writeFlow` puts them back the short way. Every edit answers a new flow: the
 * page keeps the old one for undo and for "unsaved changes".
 */
import type { components } from '~/types/api'

export type Definition = components['schemas']['AutomationDefinition']
export type Trigger = NonNullable<Definition['trigger']>
export type TriggerType = Trigger['type']
export type Condition = components['schemas']['AutomationCondition']
export type Step = components['schemas']['AutomationStep']
export type StepType = Step['type']

export const STEP_TYPES: readonly StepType[] = ['send_text', 'send_template', 'wait', 'branch', 'tag', 'assign', 'handoff', 'set_field', 'create_note', 'webhook', 'stop']
export const MAX_STEPS = 50
export const MAX_CONDITIONS = 10

export interface Flow {
  trigger: Trigger | null
  conditions: Condition[]
  onOrder: boolean
  settings: { purpose: 'utility' | 'marketing'; cooldown_minutes: number; once_per_contact: boolean }
  /** The first one is where a run starts. `next` is always written (null: the run ends there), except on a branch. */
  steps: Step[]
}

export const ends = (s: Pick<Step, 'type'>) => s.type === 'stop' || s.type === 'handoff'
export const findStep = (flow: Pick<Flow, 'steps'>, id: string | null | undefined): Step | null => (id ? flow.steps.find((s) => s.id === id) ?? null : null)

export function readFlow(definition: Definition | null | undefined): Flow {
  const d = definition ?? {}
  const raw = Array.isArray(d.steps) ? d.steps : []
  return {
    trigger: d.trigger?.type ? { ...d.trigger } : null,
    conditions: Array.isArray(d.conditions) ? d.conditions.map((c) => ({ ...c })) : [],
    onOrder: !!d.exit?.on_order,
    settings: { purpose: d.settings?.purpose === 'marketing' ? 'marketing' : 'utility', cooldown_minutes: d.settings?.cooldown_minutes ?? 0, once_per_contact: !!d.settings?.once_per_contact },
    steps: raw.map((s, i) => {
      if (s.type === 'branch') { const { next: _, ...rest } = s; return { ...rest, then: s.then ?? null, else: s.else ?? null } }
      return { ...s, next: ends(s) ? null : 'next' in s ? s.next ?? null : raw[i + 1]?.id ?? null }
    }),
  }
}

/** The definition to save: a `next` that is only the step after it, and settings left as they were, are not written. */
export function writeFlow(flow: Flow): Definition {
  const settings: NonNullable<Definition['settings']> = { purpose: flow.settings.purpose }
  if (flow.settings.cooldown_minutes > 0) settings.cooldown_minutes = flow.settings.cooldown_minutes
  if (flow.settings.once_per_contact) settings.once_per_contact = true
  return {
    ...(flow.trigger ? { trigger: flow.trigger } : {}),
    ...(flow.conditions.length ? { conditions: flow.conditions } : {}),
    ...(flow.onOrder ? { exit: { on_order: true } } : {}),
    settings,
    steps: flow.steps.map((s, i) => {
      if (s.type === 'branch') return s
      const { next, ...rest } = s
      return ends(s) || (next ?? null) === (flow.steps[i + 1]?.id ?? null) ? rest : { ...rest, next: next ?? null }
    }),
  }
}
/** The order of an object's keys means nothing (the database gives them back in its own order); the order of a list does. */
const canonical = (v: unknown): string => JSON.stringify(v, (_, x: unknown) => (x && typeof x === 'object' && !Array.isArray(x) ? Object.fromEntries(Object.entries(x).sort(([a], [b]) => (a < b ? -1 : 1))) : x))
export const sameFlow = (a: Flow, b: Flow) => canonical(writeFlow(a)) === canonical(writeFlow(b))

// ---- where steps go -----------------------------------------------------------------------------------------------------

const targets = (s: Step): string[] => (s.type === 'branch' ? [s.then, s.else] : [s.next]).filter((x): x is string => !!x)

/** Every step reached from `from` (itself included), in the order a run meets them (then before else). */
export function reachable(steps: readonly Step[], from: string | null | undefined): string[] {
  const seen: string[] = []
  const visit = (id: string | null | undefined) => {
    const s = findStep({ steps: steps as Step[] }, id)
    if (!s || seen.includes(s.id)) return
    seen.push(s.id)
    targets(s).forEach(visit)
  }
  visit(from)
  return seen
}

/** Where the two sides of a branch meet again; null when they don't. */
export function joinOf(steps: readonly Step[], branch: Step): string | null {
  if (!branch.then || !branch.else) return null
  const other = new Set(reachable(steps, branch.else))
  const both = reachable(steps, branch.then).filter((id) => other.has(id))
  // the first of them: the one no other shared step leads to
  return both.find((id) => !both.some((x) => x !== id && reachable(steps, x).includes(id))) ?? null
}

/** A place a step can be added: after `from` along an edge, or where a branch's sides meet (`before`: that step). */
export interface Slot { from: string | null; edge: 'start' | 'next' | 'then' | 'else' | 'join'; before?: string }
export interface Chain {
  nodes: FlowNode[]
  /** After the last step: where one can be added, and where the run goes from there (null: it ends). Absent after a step that ends the run or a branch that never meets again. */
  end: { slot: Slot; to: string | null } | null
}
export interface FlowNode { step: Step; slot: Slot; lanes?: { then: Chain; else: Chain } }

/** The flow as nested chains, for drawing: a branch holds its two sides, and what comes after them follows it. */
export function layoutFlow(flow: Pick<Flow, 'steps'>): { main: Chain; loose: Step[] } {
  const { steps } = flow
  const seen = new Set<string>()
  const chain = (start: string | null, at: Slot, stops: string[]): Chain => {
    const nodes: FlowNode[] = []
    let id = start
    let slot = at
    for (;;) {
      const step = findStep(flow, id)
      if (!step || stops.includes(step.id) || seen.has(step.id)) return { nodes, end: { slot, to: step?.id ?? null } }
      seen.add(step.id)
      if (ends(step)) { nodes.push({ step, slot }); return { nodes, end: null } }
      if (step.type !== 'branch') {
        nodes.push({ step, slot })
        slot = { from: step.id, edge: 'next' }
        id = step.next ?? null
        continue
      }
      const join = joinOf(steps, step)
      const inner = join ? [...stops, join] : stops
      const lanes = { then: chain(step.then ?? null, { from: step.id, edge: 'then' }, inner), else: chain(step.else ?? null, { from: step.id, edge: 'else' }, inner) }
      nodes.push({ step, slot, lanes })
      if (!join || stops.includes(join)) return { nodes, end: null }
      slot = { from: step.id, edge: 'join', before: join }
      id = join
    }
  }
  const main = chain(steps[0]?.id ?? null, { from: null, edge: 'start' }, [])
  return { main, loose: steps.filter((s) => !seen.has(s.id)) }
}

// ---- edits --------------------------------------------------------------------------------------------------------------

const clone = (steps: readonly Step[]): Step[] => steps.map((s) => ({ ...s }))
function redirect(steps: Step[], from: string, to: string | null) {
  for (const s of steps) {
    if (s.type === 'branch') { if (s.then === from) s.then = to; if (s.else === from) s.else = to }
    else if (s.next === from) s.next = to
  }
}
/** Steps in the order a run meets them (so the saved list reads naturally), the ones nothing leads to last. */
function inOrder(steps: Step[], first: string | null): Step[] {
  const order = reachable(steps, first)
  return [...order.map((id) => steps.find((s) => s.id === id)!), ...steps.filter((s) => !order.includes(s.id))]
}

export function newStepId(steps: readonly Step[], type: StepType): string {
  for (let n = 1; ; n++) if (!steps.some((s) => s.id === `${type}_${n}`)) return `${type}_${n}`
}
export function blankStep(type: StepType, id: string): Step {
  switch (type) {
    case 'send_text': return { id, type, text: { ar: '', en: '' } }
    case 'send_template': return { id, type, template: { name: '', language: '', params: [] } }
    case 'wait': return { id, type, minutes: 60 }
    case 'branch': return { id, type, condition: { field: 'contact.orders', op: 'gte', value: 1 } }
    case 'tag': return { id, type, action: 'add' }
    case 'set_field': return { id, type, key: '', value: '' }
    case 'create_note': return { id, type, text: '' }
    case 'webhook': return { id, type, url: '' }
    default: return { id, type }
  }
}

/** Adds a step at a slot. A branch goes in with both sides leading to what came next: nothing changes until a side is filled. */
export function insertStep(flow: Flow, slot: Slot, type: StepType, make = blankStep): { flow: Flow; id: string } {
  const steps = clone(flow.steps)
  const id = newStepId(steps, type)
  const from = steps.find((s) => s.id === slot.from)
  const old = slot.edge === 'start' ? steps[0]?.id ?? null : slot.edge === 'join' ? slot.before ?? null : slot.edge === 'next' ? from?.next ?? null : from?.[slot.edge] ?? null
  const step = make(type, id)
  if (slot.edge === 'join' && slot.before) redirect(steps, slot.before, id)
  else if (slot.edge === 'next' && from) from.next = id
  else if (from && (slot.edge === 'then' || slot.edge === 'else')) from[slot.edge] = id
  if (type === 'branch') Object.assign(step, { then: old, else: old })
  else step.next = ends(step) ? null : old
  const first = slot.edge === 'start' ? id : steps[0]?.id ?? id
  return { flow: { ...flow, steps: inOrder([...steps, step], first) }, id }
}

/** A step that ends the run can't go where steps would be left behind it. */
export function canInsert(flow: Flow, slot: Slot, type: StepType): boolean {
  if (flow.steps.length >= MAX_STEPS) return false
  if (type !== 'stop' && type !== 'handoff') return true
  const before = layoutFlow(flow).loose.length
  return layoutFlow(insertStep(flow, slot, type).flow).loose.length === before
}

/** Takes a step out and joins what is around it. Removing a branch takes with it the steps only its lost side led to. */
export function removeStep(flow: Flow, id: string): { flow: Flow; removed: string[] } {
  const gone = findStep(flow, id)
  if (!gone) return { flow, removed: [] }
  const to = gone.type === 'branch' ? joinOf(flow.steps, gone) ?? gone.then ?? gone.else ?? null : gone.next ?? null
  const wasFirst = flow.steps[0]?.id === id
  const loose = new Set(layoutFlow(flow).loose.map((s) => s.id))
  const steps = clone(flow.steps).filter((s) => s.id !== id)
  redirect(steps, id, to)
  const first = wasFirst ? to : flow.steps[0]!.id
  const kept = new Set(reachable(steps, first))
  const left = steps.filter((s) => kept.has(s.id) || (loose.has(s.id) && s.id !== id))
  return { flow: { ...flow, steps: inOrder(left, first) }, removed: flow.steps.filter((s) => !left.some((x) => x.id === s.id)).map((s) => s.id) }
}

/** The step it would change places with, or null: only plain steps next to each other on the same path can. */
export function neighbour(flow: Pick<Flow, 'steps'>, id: string, dir: 'up' | 'down'): string | null {
  const plain = (s: Step | null | undefined): s is Step => !!s && s.type !== 'branch' && !ends(s)
  const search = (chain: Chain): string | null | undefined => {
    for (const [i, n] of chain.nodes.entries()) {
      if (n.step.id === id) { const other = chain.nodes[i + (dir === 'up' ? -1 : 1)]?.step; return plain(n.step) && plain(other) ? other.id : null }
      if (n.lanes) for (const lane of [n.lanes.then, n.lanes.else]) { const hit = search(lane); if (hit !== undefined) return hit }
    }
    return undefined
  }
  return search(layoutFlow(flow).main) ?? null
}
export function moveStep(flow: Flow, id: string, dir: 'up' | 'down'): Flow {
  const other = neighbour(flow, id, dir)
  if (!other) return flow
  const [a, b] = dir === 'up' ? [other, id] : [id, other] // a → b becomes b → a
  const steps = clone(flow.steps)
  const A = steps.find((s) => s.id === a)!
  const B = steps.find((s) => s.id === b)!
  const after = B.next ?? null
  redirect(steps, a, b)
  B.next = a
  A.next = after
  return { ...flow, steps: inOrder(steps, flow.steps[0]!.id === a ? b : flow.steps[0]!.id) }
}

export function updateStep(flow: Flow, id: string, patch: Partial<Step>): Flow {
  return { ...flow, steps: flow.steps.map((s) => (s.id === id ? clean({ ...s, ...patch }) : s)) }
}
/** The API refuses a key it doesn't expect to be empty: an undefined one is left out. */
function clean<T extends object>(o: T): T {
  return Object.fromEntries(Object.entries(o).filter(([, v]) => v !== undefined)) as T
}
