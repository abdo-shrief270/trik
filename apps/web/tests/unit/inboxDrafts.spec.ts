import { describe, expect, it } from 'vitest'
import type { Message } from '../../layers/inbox/composables/useInbox'
import { dropUnsent, giveBack, keepUnsent, settleSent, unsentOf } from '../../layers/inbox/utils/drafts'
import { chipsThatFit, CHIP_MORE } from '../../layers/inbox/utils/chips'
import { isolate, plainName } from '../../layers/inbox/utils/bidi'

const m = (id: string, over: Partial<Message> = {}) => ({ id, direction: 'out', type: 'text', ...over }) as Message

describe('messages not sent yet', () => {
  it('stay with their own chat and person, newest first, once each', () => {
    keepUnsent('u1:a', m('local-1'))
    keepUnsent('u1:a', m('local-2'))
    keepUnsent('u1:a', m('local-1', { status: 'failed' }))
    expect(unsentOf('u1:a').map((x) => [x.id, x.status])).toEqual([['local-1', 'failed'], ['local-2', undefined]])
    expect(unsentOf('u1:b')).toEqual([])
    expect(unsentOf('u2:a')).toEqual([])
    dropUnsent('u1:a', 'local-1')
    dropUnsent('u1:a', 'local-2')
    expect(unsentOf('u1:a')).toEqual([])
  })
  it('give way to the server\'s message in place, never twice', () => {
    const list = [m('new'), m('local-1'), m('old')]
    expect(settleSent(list, 'local-1', m('s1')).map((x) => x.id)).toEqual(['new', 's1', 'old'])
    expect(settleSent([m('s1'), m('local-1')], 'local-1', m('s1')).map((x) => x.id)).toEqual(['s1'])
    expect(settleSent(list, 'local-1', undefined)).toBe(list)
  })
  it('a refused text comes back before what was typed since', () => {
    expect(giveBack('first', '')).toBe('first')
    expect(giveBack('first', 'second')).toBe('first\nsecond')
    expect(giveBack('', 'second')).toBe('second')
    expect(giveBack('same', 'same')).toBe('same')
  })
})

describe('the chips of a row', () => {
  it('shows whole chips only, and leaves room for "+n"', () => {
    expect(chipsThatFit([60, 60, 60], 200)).toBe(3)
    expect(chipsThatFit([60, 60, 60], 180)).toBe(2)
    expect(chipsThatFit([60, 60, 60], 60 * 2 + 4 + 4 + CHIP_MORE - 1)).toBe(1)
  })
  it('always shows the first, and all of them before the row is laid out', () => {
    expect(chipsThatFit([400, 20], 200)).toBe(1)
    expect(chipsThatFit([50, 50], 0)).toBe(2)
    expect(chipsThatFit([], 200)).toBe(0)
  })
})

describe('names other people chose', () => {
  it('lose the characters that turn the text around', () => {
    expect(plainName('photo‮gpj.exe')).toBe('photogpj.exe')
    expect(plainName('كريم')).toBe('كريم')
    // a name cannot close the isolate it is put in
    expect(isolate('a⁩‮b')).toBe('⁨ab⁩')
    expect(isolate('‮')).toBe('')
  })
})
