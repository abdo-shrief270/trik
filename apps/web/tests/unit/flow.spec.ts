import { describe, expect, it } from 'vitest'
import { canInsert, insertStep, joinOf, layoutFlow, moveStep, neighbour, newStepId, readFlow, removeStep, sameFlow, updateStep, writeFlow, type Chain, type Definition, type Flow } from '../../layers/automations/utils/flow'

const wait = (id: string, next?: string | null) => ({ id, type: 'wait' as const, minutes: 5, ...(next === undefined ? {} : { next }) })
const branch = (id: string, yes: string | null, no: string | null) => ({ id, type: 'branch' as const, condition: { field: 'contact.orders', op: 'gte' as const, value: 1 }, then: yes, else: no })
const flow = (...steps: NonNullable<Definition['steps']>): Flow => readFlow({ trigger: { type: 'order_created' }, steps })
/** A chain as text: "a b?(c | d) e". */
const draw = (c: Chain): string => c.nodes.map((n) => (n.lanes ? `${n.step.id}?(${draw(n.lanes.then)} | ${draw(n.lanes.else)})` : n.step.id)).join(' ')
const drawn = (f: Flow) => draw(layoutFlow(f).main)

describe('reading and writing a definition', () => {
  it('makes every edge explicit, and writes back exactly what the API sent', () => {
    const d: Definition = { trigger: { type: 'order_created' }, conditions: [{ field: 'contact.tier', op: 'eq', value: 'vip' }], exit: { on_order: true }, settings: { purpose: 'marketing', cooldown_minutes: 60 }, steps: [wait('a'), wait('b', null), wait('c')] }
    const f = readFlow(d)
    expect(f.steps.map((s) => s.next)).toEqual(['b', null, null])
    expect(writeFlow(f)).toEqual(d)
    expect(sameFlow(f, readFlow(writeFlow(f)))).toBe(true)
  })

  it('takes the same flow for the same, whatever order the database gives its keys back in', () => {
    const f = flow({ id: 'a', type: 'send_text', text: { ar: 'x', en: 'y' } }, wait('b'))
    const back = { ...f, steps: [{ type: 'send_text' as const, text: { en: 'y', ar: 'x' }, next: 'b', id: 'a' }, f.steps[1]!] }
    expect(sameFlow(f, back)).toBe(true)
    expect(sameFlow(f, { ...f, steps: [...f.steps].reverse() })).toBe(false)
    expect(sameFlow(f, updateStep(f, 'b', { minutes: 6 }))).toBe(false)
  })

  it('reads an empty draft, and PHP\'s [] for an empty object', () => {
    expect(readFlow(null)).toMatchObject({ trigger: null, steps: [], conditions: [], onOrder: false })
    expect(readFlow({ exit: [], settings: [] } as unknown as Definition).settings).toEqual({ purpose: 'utility', cooldown_minutes: 0, once_per_contact: false })
  })

  it('never writes a next on a step that ends the run, or on a branch', () => {
    const out = writeFlow(flow({ id: 's', type: 'stop' }, branch('b', null, null), wait('x')))
    expect(out.steps!.every((s) => !('next' in s))).toBe(true)
  })
})

describe('drawing', () => {
  it('draws a straight flow, and where a step can be added at its end', () => {
    const l = layoutFlow(flow(wait('a'), wait('b')))
    expect(draw(l.main)).toBe('a b')
    expect(l.main.end).toEqual({ slot: { from: 'b', edge: 'next' }, to: null })
    expect(layoutFlow(flow()).main.end).toEqual({ slot: { from: null, edge: 'start' }, to: null })
  })

  it('puts what follows both sides of a branch after it', () => {
    const f = flow(branch('q', 'y', 'n'), wait('y', 'end'), wait('n', 'end'), wait('end'))
    expect(joinOf(f.steps, f.steps[0]!)).toBe('end')
    expect(drawn(f)).toBe('q?(y | n) end')
    // one side empty: it goes straight on
    expect(drawn(flow(branch('q', 'y', 'end'), wait('y', 'end'), wait('end')))).toBe('q?(y | ) end')
  })

  it('keeps sides that never meet apart, and nests branches', () => {
    expect(drawn(flow(branch('q', 'y', null), wait('y', null)))).toBe('q?(y | )')
    expect(drawn(flow(branch('q', 'r', 'n'), branch('r', 'a', 'end'), wait('a', 'end'), wait('n', 'end'), wait('end')))).toBe('q?(r?(a | ) | n) end')
  })

  it('names the steps nothing leads to', () => {
    expect(layoutFlow(flow(wait('a', null), wait('lost'))).loose.map((s) => s.id)).toEqual(['lost'])
  })

  it('survives a loop a broken draft could hold', () => {
    expect(drawn(flow(wait('a', 'b'), wait('b', 'a')))).toBe('a b')
  })
})

describe('adding', () => {
  it('adds at the start, in the middle and at the end', () => {
    const f = flow(wait('a'), wait('b'))
    expect(drawn(insertStep(f, { from: null, edge: 'start' }, 'tag').flow)).toBe('tag_1 a b')
    expect(drawn(insertStep(f, { from: 'a', edge: 'next' }, 'tag').flow)).toBe('a tag_1 b')
    expect(drawn(insertStep(f, { from: 'b', edge: 'next' }, 'tag').flow)).toBe('a b tag_1')
    expect(drawn(insertStep(flow(), { from: null, edge: 'start' }, 'wait').flow)).toBe('wait_1')
    expect(newStepId([wait('wait_1')], 'wait')).toBe('wait_2')
  })

  it('adds a branch that changes nothing until a side is filled', () => {
    const one = insertStep(flow(wait('a'), wait('b')), { from: 'a', edge: 'next' }, 'branch').flow
    expect(drawn(one)).toBe('a branch_1?( | ) b')
    const two = insertStep(one, { from: 'branch_1', edge: 'then' }, 'tag').flow
    expect(drawn(two)).toBe('a branch_1?(tag_1 | ) b')
    // where the sides meet: before the shared step, for both
    expect(drawn(insertStep(two, { from: 'branch_1', edge: 'join', before: 'b' }, 'wait').flow)).toBe('a branch_1?(tag_1 | ) wait_1 b')
  })

  it('refuses an ending that would leave steps behind it', () => {
    const f = flow(wait('a'), wait('b'))
    expect(canInsert(f, { from: 'a', edge: 'next' }, 'stop')).toBe(false)
    expect(canInsert(f, { from: 'b', edge: 'next' }, 'stop')).toBe(true)
    // one side of a branch may end: the other still reaches what follows
    const q = flow(branch('q', 'end', 'end'), wait('end'))
    expect(canInsert(q, { from: 'q', edge: 'else' }, 'handoff')).toBe(true)
    expect(canInsert(flow(...Array.from({ length: 50 }, (_, i) => wait(`w${i}`))), { from: 'w49', edge: 'next' }, 'wait')).toBe(false)
  })
})

describe('removing and moving', () => {
  it('joins what is around a removed step', () => {
    const f = flow(wait('a'), wait('b'), wait('c'))
    expect(drawn(removeStep(f, 'b').flow)).toBe('a c')
    expect(drawn(removeStep(f, 'a').flow)).toBe('b c')
    expect(drawn(removeStep(flow(wait('a')), 'a').flow)).toBe('')
  })

  it('says which steps go with a branch', () => {
    const f = flow(branch('q', 'y', 'n'), wait('y', 'end'), wait('n', 'end'), wait('end'))
    const r = removeStep(f, 'q')
    expect(drawn(r.flow)).toBe('end')
    expect(r.removed.sort()).toEqual(['n', 'q', 'y'])
  })

  it('swaps neighbours on one path only', () => {
    const f = flow(wait('a'), wait('b'), wait('c'))
    expect(drawn(moveStep(f, 'b', 'up'))).toBe('b a c')
    expect(drawn(moveStep(f, 'b', 'down'))).toBe('a c b')
    expect(moveStep(f, 'a', 'up')).toBe(f)
    const q = flow(wait('a'), branch('q', 'y', 'end'), wait('y', 'end'), wait('end'))
    expect(neighbour(q, 'a', 'down')).toBeNull()
    expect(neighbour(q, 'y', 'down')).toBeNull()
    expect(neighbour(q, 'end', 'up')).toBeNull()
  })

  it('changes one step and leaves a cleared field out', () => {
    const f = updateStep(flow({ id: 'x', type: 'assign', user_id: 'u' }), 'x', { user_id: undefined, team_id: 't' })
    expect(writeFlow(f).steps).toEqual([{ id: 'x', type: 'assign', team_id: 't' }])
  })
})
