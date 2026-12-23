import { describe, expect, it } from 'vitest'
import { csvFile } from '../../layers/settings/utils/audit'
import { erasesMore, retentionBody, retentionChoices } from '../../layers/settings/utils/privacy'

describe('retention (S27)', () => {
  const kept = { conversations_days: '', media_days: '365', logs_days: '90' }
  it('asks before a save that erases more, and only then', () => {
    expect(erasesMore(kept, { ...kept, conversations_days: '730' })).toBe(true)
    expect(erasesMore(kept, { ...kept, media_days: '30' })).toBe(true)
    expect(erasesMore(kept, { ...kept, media_days: '730' })).toBe(false)
    expect(erasesMore(kept, { ...kept, logs_days: '' })).toBe(false)
  })
  it('sends days, and nothing for keep forever', () => {
    expect(retentionBody({ media_days: '365', logs_days: '' })).toEqual({ media_days: 365, logs_days: null })
    expect(retentionChoices('45', 30, 400)).toEqual([30, 45, 90, 180, 365])
  })
})

describe('the audit log as a CSV (S29)', () => {
  it('quotes, and never lets a name run as a formula', () => {
    expect(csvFile([['a,b', 'say "hi"'], ['=1+1', '@x']])).toBe('\uFEFF"a,b","say ""hi"""\r\n\'=1+1,\'@x\r\n')
  })
})
