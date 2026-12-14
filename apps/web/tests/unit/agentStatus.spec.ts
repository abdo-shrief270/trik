import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AGENT_DOT, AGENT_STATUSES, createAgentHeartbeat, isAgentStatus } from '../../app/utils/agentStatus'
import { asEvent } from '../../app/utils/realtime'

describe('the agent heartbeat (#86)', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('beats at once on start, then about once a minute', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    expect(send).not.toHaveBeenCalled()
    hb.start()
    expect(send).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(59_000)
    expect(send).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(1_000)
    expect(send).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(180_000)
    expect(send).toHaveBeenCalledTimes(5)
    expect(hb.running).toBe(true)
  })

  it('stops while the app is hidden and beats again when it comes back', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    hb.start()
    vi.advanceTimersByTime(30_000)
    hb.setVisible(false)
    expect(hb.running).toBe(false)
    vi.advanceTimersByTime(600_000)
    expect(send).toHaveBeenCalledTimes(1)
    hb.setVisible(true)
    expect(send).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(60_000)
    expect(send).toHaveBeenCalledTimes(3)
  })

  it('does not flood the API when the tab is switched back and forth', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    hb.start()
    for (let i = 0; i < 10; i++) {
      vi.advanceTimersByTime(500)
      hb.setVisible(false)
      vi.advanceTimersByTime(500)
      hb.setVisible(true)
    }
    // ten seconds of switching: still only the first beat
    expect(send).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(5_000)
    expect(send).toHaveBeenCalledTimes(2)
    // and from there once a minute again
    vi.advanceTimersByTime(60_000)
    expect(send).toHaveBeenCalledTimes(3)
  })

  it('hidden before the pending beat went out: nothing is sent', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    hb.start()
    vi.advanceTimersByTime(1_000)
    hb.setVisible(false)
    hb.setVisible(true) // a beat is due in 14 s
    hb.setVisible(false)
    vi.advanceTimersByTime(120_000)
    expect(send).toHaveBeenCalledTimes(1)
  })

  it('stops for good on sign-out, and nothing starts while hidden', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    hb.start()
    hb.stop()
    vi.advanceTimersByTime(600_000)
    expect(send).toHaveBeenCalledTimes(1)
    hb.setVisible(false)
    hb.setVisible(true)
    expect(send).toHaveBeenCalledTimes(1)
    expect(hb.running).toBe(false)

    const hidden = vi.fn()
    const other = createAgentHeartbeat(hidden)
    other.setVisible(false)
    other.start()
    vi.advanceTimersByTime(300_000)
    expect(hidden).not.toHaveBeenCalled()
    other.setVisible(true)
    expect(hidden).toHaveBeenCalledTimes(1)
  })

  it('restarting (another workspace) beats at once, with one timer only', () => {
    const send = vi.fn()
    const hb = createAgentHeartbeat(send)
    hb.start()
    vi.advanceTimersByTime(10_000)
    hb.start()
    expect(send).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(60_000)
    expect(send).toHaveBeenCalledTimes(3)
  })
})

describe('agent status', () => {
  it('knows the three statuses, each with its own dot, and never uses lime', () => {
    expect(AGENT_STATUSES).toEqual(['online', 'away', 'offline'])
    expect(isAgentStatus('away')).toBe(true)
    expect(isAgentStatus('busy')).toBe(false)
    expect(new Set(Object.values(AGENT_DOT)).size).toBe(3)
    for (const cls of Object.values(AGENT_DOT)) expect(cls).not.toMatch(/lime/)
  })

  it('reads the live events, and drops a status it does not know', () => {
    expect(asEvent({ type: 'agent.status_changed', user_id: 'u', status: 'away', source: 'auto', at: '2026-12-14T10:00:00Z' })?.type).toBe('agent.status_changed')
    expect(asEvent({ type: 'agent.status_changed', user_id: 'u', status: 'busy' })).toBeNull()
    expect(asEvent({ type: 'conversation.response_overdue', id: 'c', assignee_id: null, team_id: null, due_at: '2026-12-14T10:00:00Z' })?.type).toBe('conversation.response_overdue')
  })
})
