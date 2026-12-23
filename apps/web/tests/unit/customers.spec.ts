import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { ICONS } from '../../layers/ui/utils/icons'
import {
  ATTRIBUTES_MAX, attributeKey, attributePatch, attributePayload, attributeRows, attributeValueError, canRunImport, changedFields, customerFilterCount, customerFiltersFromQuery, customerFiltersToRoute, customerSearch, customerFilterChips, customersQuery, fileSize, ignoredColumns,
  IMPORT_MAX_BYTES, importFileProblem, importOptions, importProgress, isMasked, manualFlag, mappingRows, mergeTimeline, moveRow, parseOptions, refusalFacts, refusalTone,
  NO_CUSTOMER_FILTERS, refusedRowsCsv, segmentFilters, shownPhone, tierTone, timelineLink, timelineLook, validateAttributes,
  type AttributeDefinition, type AttributeRow, type ContactFlag, type ImportReport, type TimelineEvent,
} from '../../layers/contacts/utils/customers'

const row = (over: Partial<AttributeRow> = {}): AttributeRow => ({ id: 'r1', key: 'size', label: 'Size', type: 'text', options: '', saved: false, ...over })
const def = (over: Partial<AttributeDefinition> = {}): AttributeDefinition => ({ key: 'size', label: 'Size', type: 'text', options: [], ...over })
const event = (type: string, data: Record<string, unknown> = {}, id = 'e1'): TimelineEvent => ({ id, type: type as TimelineEvent['type'], at: '2026-12-01T10:00:00Z', data })
const report = (over: Partial<ImportReport> = {}): ImportReport => ({
  id: null, status: 'preview', dry_run: true, rows: 3, valid: 2, created: 0, updated: 0, duplicates: 0, rejected: 1, errors: [],
  columns: { phone: 'موبايل', name: 'الاسم', email: null, language: null, attributes: {}, ignored: [] }, preview: [], consent: null, ...over,
})

describe('masked personal data (#85)', () => {
  it('knows a masked phone or email, and shows it as the API sent it', () => {
    expect(isMasked('+2010••••5678')).toBe(true)
    expect(isMasked('m•••@example.com')).toBe(true)
    expect(isMasked('201012345678')).toBe(false)
    expect(isMasked(null)).toBe(false)
    const format = (d: string) => `+${d}`
    expect(shownPhone('+2010••••5678', format)).toBe('+2010••••5678')
    expect(shownPhone('201012345678', format)).toBe('+201012345678')
    expect(shownPhone(null, format)).toBe('—')
  })
})

describe('value, tiers and flags', () => {
  it('never colours a tier lime, and warns from a quarter of refusals', () => {
    expect(tierTone('vip')).toBe('indigo')
    expect(tierTone('regular')).toBe('info')
    expect(tierTone('new')).toBe('neutral')
    expect(refusalTone(null)).toBe('default')
    expect(refusalTone(0.1)).toBe('default')
    expect(refusalTone(0.25)).toBe('warning')
    expect(refusalTone(0.5)).toBe('danger')
  })

  it('reads the manual flag and the numbers behind a refusals flag', () => {
    const flag = (over: Partial<ContactFlag>): ContactFlag => ({ code: 'manual', source: 'manual', reason: null, data: null, at: null, by: null, ...over })
    const flags = [flag({ code: 'refusals', source: 'risk', data: { refused: 2, finished: 3, rate: 0.67 } }), flag({ reason: 'wrong address' })]
    expect(manualFlag(flags)?.reason).toBe('wrong address')
    expect(manualFlag([flags[0]!])).toBeNull()
    expect(refusalFacts(flags[0]!)).toEqual({ refused: 2, finished: 3 })
    expect(refusalFacts(flags[1]!)).toBeNull()
    expect(refusalFacts(flag({ code: 'refusals', data: {} }))).toBeNull()
  })

  it('reads the filters from the address and ignores what it does not know', () => {
    expect(customerFiltersFromQuery({})).toEqual(NO_CUSTOMER_FILTERS)
    expect(customerFiltersFromQuery({ blocked: '1', tier: 'vip', flag: 'any', mc: 'granted', uc: 'none' })).toEqual({ blocked: true, tier: 'vip', flag: 'any', marketing: 'granted', utility: 'none', tag: null })
    expect(customerFiltersFromQuery({ blocked: ['1'], tier: 'gold', flag: ['manual'], mc: 'yes', uc: 7 })).toEqual(NO_CUSTOMER_FILTERS)
    const f = { blocked: true, tier: 'regular' as const, flag: 'refusals' as const, marketing: 'revoked' as const, utility: null, tag: null }
    expect(customerFiltersFromQuery(customerFiltersToRoute(f))).toEqual(f)
    expect(customerFiltersToRoute(NO_CUSTOMER_FILTERS)).toEqual({ blocked: undefined, tier: undefined, flag: undefined, mc: undefined, uc: undefined, tag: undefined })
    expect(customerFilterCount(f)).toBe(3)
    expect(customerFilterCount({ ...NO_CUSTOMER_FILTERS, blocked: true })).toBe(0)
  })
})

describe('the list search and its query', () => {
  it('reads text as a name and digits as a phone', () => {
    expect(customerSearch('', true)).toEqual({ state: 'empty' })
    expect(customerSearch('  ', false)).toEqual({ state: 'empty' })
    expect(customerSearch('م', true)).toEqual({ state: 'short', kind: 'name' })
    expect(customerSearch('  منى   أحمد ', false)).toEqual({ state: 'ready', kind: 'name', q: 'منى أحمد' })
    expect(customerSearch('Mona 2', false)).toEqual({ state: 'ready', kind: 'name', q: 'Mona 2' })
    expect(customerSearch('010', true)).toEqual({ state: 'short', kind: 'phone' })
    expect(customerSearch('٠١٠ ١٢٣٤', true)).toEqual({ state: 'ready', kind: 'phone', phone: '0101234' })
    expect(customerSearch('+20 10-1234', true)).toEqual({ state: 'ready', kind: 'phone', phone: '+20101234' })
    expect((customerSearch('x'.repeat(140), true) as { q: string }).q).toHaveLength(100)
  })

  it('never asks for a phone for someone who sees numbers masked', () => {
    expect(customerSearch('0101234', false)).toEqual({ state: 'phoneOff' })
    expect(customersQuery(NO_CUSTOMER_FILTERS, customerSearch('0101234', false))).toEqual({})
  })

  it('maps the filters and the search to the API query, sending only what is on', () => {
    expect(customersQuery(NO_CUSTOMER_FILTERS)).toEqual({})
    expect(customersQuery({ ...NO_CUSTOMER_FILTERS, blocked: true })).toEqual({ blocked: true })
    expect(customersQuery({ blocked: false, tier: 'vip', flag: 'any', marketing: 'granted', utility: null }, customerSearch('منى', true)))
      .toEqual({ tier: 'vip', flag: 'any', consent: { marketing: 'granted' }, q: 'منى' })
    expect(customersQuery({ blocked: true, tier: null, flag: 'manual', marketing: 'none', utility: 'revoked' }, customerSearch('+2010', true)))
      .toEqual({ blocked: true, flag: 'manual', consent: { marketing: 'none', utility: 'revoked' }, phone: '+2010' })
    // a search still too short asks for nothing
    expect(customersQuery(NO_CUSTOMER_FILTERS, customerSearch('م', true))).toEqual({})
  })

  it('lists the filters of a query as chips, known values only', () => {
    expect(customerFilterChips({ blocked: true, tier: 'vip', flag: 'any', consent: { marketing: 'granted', utility: 'none' }, q: 'منى', phone: '+2010' })).toEqual([
      { id: 'blocked' }, { id: 'tier', value: 'vip' }, { id: 'flag', value: 'any' }, { id: 'marketing', value: 'granted' }, { id: 'utility', value: 'none' }, { id: 'q', value: 'منى' }, { id: 'phone', value: '+2010' },
    ])
    expect(customerFilterChips({})).toEqual([])
    expect(customerFilterChips({ tier: 'gold', consent: 'x', blocked: 'yes' })).toEqual([])
    // every chip has its words in both languages
    for (const tree of [ar, en]) {
      expect(Object.keys(tree.customers.filter.flagIs).sort()).toEqual(['any', 'high_risk_order', 'manual', 'refusals'])
      expect(Object.keys(tree.customers.tier).sort()).toEqual(['new', 'regular', 'vip'])
      expect(Object.keys(tree.consent.status).sort()).toEqual(['granted', 'none', 'revoked'])
    }
  })

  it('shows an import\'s progress as a share', () => {
    expect(importProgress(null)).toBeNull()
    expect(importProgress({ processed: 0, total: null })).toBeNull()
    expect(importProgress({ processed: 500, total: 2000 })).toBe(0.25)
    expect(importProgress({ processed: 2500, total: 2000 })).toBe(1)
  })
})

describe('the custom fields form', () => {
  it('accepts a valid list', () => {
    expect(validateAttributes([row(), row({ id: 'r2', key: 'city', label: 'المدينة', type: 'select', options: 'القاهرة\nالجيزة' })])).toEqual({})
  })

  it('needs a name of 80 characters at most', () => {
    expect(validateAttributes([row({ label: '  ' })]).r1?.label).toBe('required')
    expect(validateAttributes([row({ label: 'x'.repeat(81) })]).r1?.label).toBe('tooLong')
    expect(validateAttributes([row({ label: 'ع'.repeat(80) })])).toEqual({})
  })

  it('needs a key the API takes, used once', () => {
    expect(validateAttributes([row({ key: '' })]).r1?.key).toBe('required')
    for (const key of ['Size', '1size', 'shoe size', 'مقاس', 'a'.repeat(41), 'size-eu']) expect(validateAttributes([row({ key })]).r1?.key, key).toBe('keyFormat')
    expect(validateAttributes([row({ key: 'a' }), row({ id: 'r2', key: 'shoe_size_2' })])).toEqual({})
    const twice = validateAttributes([row(), row({ id: 'r2' })])
    expect(twice.r1).toBeUndefined()
    expect(twice.r2?.key).toBe('keyTaken')
  })

  it('needs choices for a list, each once and not too long; other types ignore the box', () => {
    const select = (options: string) => validateAttributes([row({ type: 'select', options })]).r1?.options
    expect(select(' \n ')).toBe('optionsRequired')
    expect(select(Array.from({ length: 51 }, (_, i) => `o${i}`).join('\n'))).toBe('optionsTooMany')
    expect(select('x'.repeat(81))).toBe('optionTooLong')
    expect(select('Gold\ngold')).toBe('optionRepeated')
    expect(select('Gold\nSilver')).toBeUndefined()
    expect(validateAttributes([row({ type: 'text', options: '' })])).toEqual({})
  })

  it('splits the choices box on lines and commas (Arabic comma too)', () => {
    expect(parseOptions(' ذهبي ، فضي\nBronze,, ')).toEqual(['ذهبي', 'فضي', 'Bronze'])
  })

  it('makes a key from the name, and a numbered one for an Arabic name', () => {
    expect(attributeKey('Shoe size (EU)', [])).toBe('shoe_size_eu')
    expect(attributeKey('Size', ['size'])).toBe('size_2')
    expect(attributeKey('Size', ['size', 'size_2'])).toBe('size_3')
    expect(attributeKey('2nd phone', [])).toBe('f_2nd_phone')
    expect(attributeKey('تاريخ الميلاد', [])).toBe('field_1')
    expect(attributeKey('المقاس', ['field_1'])).toBe('field_2')
    expect(attributeKey('x'.repeat(60), [])).toMatch(/^[a-z][a-z0-9_]{0,39}$/)
  })

  it('round-trips the saved list, and sends choices only for a list', () => {
    const defs = [def(), def({ key: 'tier', label: 'Tier', type: 'select', options: ['Gold', 'Silver'] })]
    const rows = attributeRows(defs)
    expect(rows.every((r) => r.saved)).toBe(true)
    expect(attributePayload(rows)).toEqual(defs)
    expect(attributePayload([row({ label: ' Size ', key: ' size ', type: 'number', options: 'left over' })])).toEqual([{ key: 'size', label: 'Size', type: 'number', options: [] }])
  })

  it('moves a row and stays put at the edges', () => {
    expect(moveRow(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c'])
    expect(moveRow(['a', 'b', 'c'], 2, -1)).toEqual(['a', 'c', 'b'])
    expect(moveRow(['a', 'b', 'c'], 0, -1)).toEqual(['a', 'b', 'c'])
    expect(moveRow(['a', 'b', 'c'], 2, 1)).toEqual(['a', 'b', 'c'])
    expect(ATTRIBUTES_MAX).toBe(50)
  })
})

describe('a customer\'s custom values', () => {
  it('checks a value against its field', () => {
    expect(attributeValueError(def(), '')).toBeNull()
    expect(attributeValueError(def(), 'x'.repeat(501))).toBe('tooLong')
    expect(attributeValueError(def({ type: 'number' }), '٤٢')).toBeNull()
    expect(attributeValueError(def({ type: 'number' }), '4.5')).toBeNull()
    expect(attributeValueError(def({ type: 'number' }), 'forty')).toBe('number')
    expect(attributeValueError(def({ type: 'date' }), '1990-05-17')).toBeNull()
    expect(attributeValueError(def({ type: 'date' }), '17/05/1990')).toBe('date')
    expect(attributeValueError(def({ type: 'select', options: ['Gold'] }), 'gold')).toBeNull()
    expect(attributeValueError(def({ type: 'select', options: ['Gold'] }), 'Bronze')).toBe('option')
  })

  it('sends only what changed, null for a cleared value, numbers as numbers', () => {
    const defs = [def(), def({ key: 'age', type: 'number' }), def({ key: 'city' })]
    expect(attributePatch(defs, { size: 'L', age: 30 }, { size: 'L', age: '30', city: '' })).toBeNull()
    expect(attributePatch(defs, { size: 'L', age: 30 }, { size: '', age: '٣١', city: ' القاهرة ' })).toEqual({ size: null, age: 31, city: 'القاهرة' })
    // a value of a field that left the schema is never touched
    expect(attributePatch([def()], { size: 'L', old: 'x' }, { size: 'M' })).toEqual({ size: 'M' })
  })
})

describe('the timeline', () => {
  it('has an icon for every event type the contract lists, a title in both languages, and survives a new type', () => {
    const types = ['conversation_opened', 'conversation_closed', 'order_created', 'order_confirmed', 'order_shipped', 'order_delivered', 'order_returned', 'order_cancelled', 'consent_granted', 'consent_revoked', 'campaign_message', 'contact_updated', 'contact_blocked', 'contact_unblocked', 'contact_flagged', 'contact_unflagged', 'contact_imported', 'note', 'contact_deal_created', 'contact_deal_moved', 'contact_deal_won', 'contact_deal_lost', 'contact_task_created', 'contact_task_done', 'contact_merged', 'contact_merged_into', 'contact_merge_undone']
    for (const type of types) {
      expect(ICONS[timelineLook(type).icon], type).toBeTypeOf('string')
      for (const locale of [ar, en]) expect((locale.customers.timeline.type as Record<string, string>)[type], type).toBeTypeOf('string')
    }
    expect(timelineLook('order_delivered').kind).toBe('order')
    expect(timelineLook('something_new')).toEqual({ kind: 'profile', icon: 'info', tone: 'neutral' })
  })

  it('links an entry to its chat or its order', () => {
    expect(timelineLink(event('conversation_opened', { conversation_id: 'c1' }))).toEqual({ to: '/inbox?c=c1', kind: 'chat' })
    expect(timelineLink(event('note', { conversation_id: 'c1', preview: 'x' }))).toEqual({ to: '/inbox?c=c1', kind: 'chat' })
    expect(timelineLink(event('order_shipped', { order_id: 'o1', number: '#1042' }))).toEqual({ to: '/orders/o1', kind: 'order' })
    expect(timelineLink(event('order_shipped', {}))).toBeNull()
    expect(timelineLink(event('contact_blocked', { conversation_id: 'c1' }))).toBeNull()
  })

  it('names the changed fields, known ones only, attributes once', () => {
    expect(changedFields(event('contact_updated', { fields: ['name', 'attributes.size', 'attributes', 'phone', 7] }))).toEqual(['name', 'attributes'])
    expect(changedFields(event('contact_updated', {}))).toEqual([])
  })

  it('adds a page without repeating an entry', () => {
    const merged = mergeTimeline([event('note', {}, 'a'), event('order_created', {}, 'b')], [event('order_created', {}, 'b'), event('order_created', {}, 'c'), event('note', {}, 'b')])
    expect(merged.map((e) => `${e.type}:${e.id}`)).toEqual(['note:a', 'order_created:b', 'order_created:c', 'note:b'])
  })
})

describe('the import wizard', () => {
  it('checks the file before it is sent', () => {
    expect(importFileProblem(null)).toBe('missing')
    expect(importFileProblem({ name: 'customers.xlsx', size: 10 })).toBe('type')
    expect(importFileProblem({ name: 'customers.csv', size: 0 })).toBe('empty')
    expect(importFileProblem({ name: 'customers.csv', size: IMPORT_MAX_BYTES + 1 })).toBe('tooLarge')
    expect(importFileProblem({ name: 'العملاء.CSV', size: IMPORT_MAX_BYTES })).toBeNull()
    expect(importFileProblem({ name: 'numbers.txt', size: 12 })).toBeNull()
  })

  it('the mapping step lists the four fields with the columns the server recognised (Arabic headers), then the custom fields', () => {
    const rows = mappingRows({ phone: 'موبايل', name: 'الاسم', email: null, language: 'اللغة', attributes: { size: 'المقاس', old_key: 'Legacy' }, ignored: ['ملاحظات', ' '] }, [def({ label: 'المقاس' })])
    expect(rows).toEqual([
      { id: 'phone', field: 'phone', label: null, header: 'موبايل' },
      { id: 'name', field: 'name', label: null, header: 'الاسم' },
      { id: 'email', field: 'email', label: null, header: null },
      { id: 'language', field: 'language', label: null, header: 'اللغة' },
      { id: 'attribute:size', field: 'attribute', label: 'المقاس', header: 'المقاس' },
      { id: 'attribute:old_key', field: 'attribute', label: 'old_key', header: 'Legacy' },
    ])
  })

  it('a file without a header row still shows the four fields, and the ignored columns drop blanks', () => {
    expect(mappingRows({ phone: null, name: null, email: null, language: null, attributes: {}, ignored: [] }).map((r) => r.header)).toEqual([null, null, null, null])
    expect(mappingRows(null)).toHaveLength(4)
    expect(ignoredColumns({ phone: 'phone', name: null, email: null, language: null, attributes: {}, ignored: ['notes', '', '  '] })).toEqual(['notes'])
    expect(ignoredColumns(undefined)).toEqual([])
  })

  it('every mapped field and refusal reason has copy in both languages', () => {
    for (const locale of [ar, en]) {
      for (const f of ['phone', 'name', 'email', 'language']) expect((locale.customers.import.mapping.fields as Record<string, string>)[f], f).toBeTypeOf('string')
      for (const r of ['missing-phone', 'invalid-phone', 'invalid-email', 'invalid-language', 'invalid-attribute']) expect((locale.customers.import.reasons as Record<string, string>)[r], r).toBeTypeOf('string')
    }
  })

  it('only a checked file with something valid can be imported', () => {
    expect(canRunImport(null)).toBe(false)
    expect(canRunImport(report())).toBe(true)
    expect(canRunImport(report({ valid: 0 }))).toBe(false)
    expect(canRunImport(report({ dry_run: false, status: 'done' }))).toBe(false)
  })

  it('sends overwrite only for someone who may edit contacts, and consent only with the attestation', () => {
    const all = { update: true, consent: true }
    expect(importOptions({ overwrite: true, consent: false, attested: false }, all)).toEqual({ overwrite: true, marketing_consent: false, attested: false, problem: null })
    // a marketer: may import and record consent, may not overwrite what the team typed
    expect(importOptions({ overwrite: true, consent: true, attested: true }, { update: false, consent: true })).toEqual({ overwrite: false, marketing_consent: true, attested: true, problem: null })
    expect(importOptions({ overwrite: false, consent: true, attested: false }, all).problem).toBe('attest')
    // without consent.manage the tick is never sent, attested or not
    expect(importOptions({ overwrite: false, consent: true, attested: true }, { update: true, consent: false })).toEqual({ overwrite: false, marketing_consent: false, attested: false, problem: null })
  })
})

describe('the export', () => {
  it('sizes a file in KB or MB', () => {
    expect(fileSize(null)).toBeNull()
    expect(fileSize(300)).toEqual({ value: 1, unit: 'kb' })
    expect(fileSize(421_888)).toEqual({ value: 412, unit: 'kb' })
    expect(fileSize(13_002_342)).toEqual({ value: 12.4, unit: 'mb' })
  })
})

describe('the tag filter, segments and refused rows (W10, W12)', () => {
  const TAG = '0b9c1d2e-6a43-4c55-9f1e-000000000001'
  it('keeps a tag in the address and in the query', () => {
    const f = customerFiltersFromQuery({ tag: TAG.toUpperCase() })
    expect(f.tag).toBe(TAG)
    expect(customersQuery(f)).toEqual({ tag: TAG })
    expect(customerFiltersFromQuery({ tag: 'vip' }).tag).toBeNull()
    expect(customerFilterChips({ tag: TAG })).toEqual([{ id: 'tag', value: TAG }])
  })
  it('saves the filters as a segment, never the search', () => {
    expect(segmentFilters(NO_CUSTOMER_FILTERS)).toBeNull()
    expect(segmentFilters({ ...NO_CUSTOMER_FILTERS, tier: 'vip', marketing: 'granted' })).toEqual({ tier: 'vip', consent: { marketing: 'granted' } })
  })
  it('writes the refused rows so a spreadsheet never runs one', () => {
    const csv = refusedRowsCsv([
      { line: 18, column: 'phone', value: '=HYPERLINK("x")', reason: 'invalid-phone' },
      { line: 77, column: null, value: '+44 20 0000 0000', reason: 'invalid-phone' },
      { line: 90, column: 'a,b', value: '+cmd|x', reason: 'missing-phone' },
    ], { line: 'Row', column: 'Column', value: 'Value', reason: 'Why' }, (code) => code)
    expect(csv.split('\r\n')).toEqual(['\uFEFFRow,Column,Value,Why', '18,phone,"\'=HYPERLINK(""x"")",invalid-phone', '77,,+44 20 0000 0000,invalid-phone', '90,"a,b",\'+cmd|x,missing-phone', ''])
    // hidden characters or spaces before the sign, and the semicolon other spreadsheets split on
    const head = { line: 'Row', column: 'Column', value: 'Value', reason: 'Why' }
    const value = (v: string) => refusedRowsCsv([{ line: 1, column: null, value: v, reason: 'invalid-phone' }], head, (c) => c).split('\r\n')[1]
    expect(value('\u200f=1+1')).toBe("1,,'\u200f=1+1,invalid-phone")
    expect(value(' @x')).toBe("1,, '@x,invalid-phone".replace(" '@", "' @"))
    expect(value('a;=1+1')).toBe('1,,"a;=1+1",invalid-phone')
  })
})
