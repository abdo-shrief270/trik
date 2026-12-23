import { describe, expect, it } from 'vitest'
import { attachErrorKey, fileReady, fileSize, fileWaiting } from '../../layers/inbox/utils/attachments'
import { humanAgentOpen, replyOpen, textLimit } from '../../layers/inbox/utils/templates'

const NOW = Date.parse('2026-12-23T10:00:00Z')

describe('files in a chat', () => {
  it('shows a size in KB, then MB', () => {
    expect(fileSize(10, String)).toBe('1 KB')
    expect(fileSize(245_760, String)).toBe('240 KB')
    expect(fileSize(3_565_158, String)).toBe('3.4 MB')
    expect(fileSize(null, String)).toBe('')
  })
  it('opens only a clean file that is stored, and waits only for one on its way', () => {
    expect(fileReady({ id: 'a', status: 'clean' })).toBe(true)
    expect(fileReady({ id: null, status: 'clean' })).toBe(false)
    expect(fileReady({ id: 'a', status: 'infected' })).toBe(false)
    expect(fileWaiting({ status: 'pending' })).toBe(true)
    expect(fileWaiting({ status: 'expired' })).toBe(false)
  })
  it('has words for the API\'s own refusals only', () => {
    expect(attachErrorKey('media-too-large')).toBe('inbox.attach.errors.media-too-large')
    expect(attachErrorKey('rate-limited')).toBeNull()
  })
})

describe('when a reply can go out, per channel', () => {
  const closed = { open: false, closes_at: '2026-12-22T10:00:00Z' }
  it('WhatsApp: only inside the 24 hours', () => {
    expect(replyOpen('whatsapp', { open: true, closes_at: '2026-12-23T11:00:00Z' }, NOW)).toBe(true)
    expect(replyOpen('whatsapp', closed, NOW)).toBe(false)
    expect(replyOpen(null, { open: true, closes_at: null }, NOW)).toBe(false)
  })
  it('Messenger and Instagram: a person may still answer until the human agent time', () => {
    const w = { ...closed, human_agent_until: '2026-12-25T10:00:00Z' }
    expect(humanAgentOpen(w, NOW)).toBe(true)
    expect(replyOpen('instagram', w, NOW)).toBe(true)
    expect(replyOpen('messenger', closed, NOW)).toBe(false)
    expect(replyOpen('whatsapp', w, NOW)).toBe(false)
  })
  it('the website chat has no clock: always open', () => {
    expect(replyOpen('webchat', { open: true, closes_at: null }, NOW)).toBe(true)
  })
  it('knows each channel\'s text limit', () => {
    expect([textLimit('whatsapp'), textLimit('instagram'), textLimit('messenger'), textLimit('webchat')]).toEqual([4096, 1000, 2000, 2000])
  })
})
