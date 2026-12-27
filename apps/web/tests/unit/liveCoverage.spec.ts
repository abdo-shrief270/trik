import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import { LIVE_DATA, liveDataName } from '../../app/utils/liveData'

/*
 * A list, a number or a banner that stands still until a reload is a bug nobody sees while writing it. So every screen that reads
 * from the API either follows live changes or says here why it doesn't:
 * - `useAsyncData`: its key is in LIVE_DATA (app/utils/liveData.ts);
 * - a file that asks by itself: it has `useLive()`, `useLiveCounts()`, `onRealtime()` or the areas of `useCursorPages()`, or is in STILL.
 * The areas themselves are the API's (apps/api/config/live.php).
 */
const root = join(__dirname, '../..')
const files = (dir: string): string[] => readdirSync(join(root, dir)).flatMap((f) => {
  const path = join(dir, f)
  if (statSync(join(root, path)).isDirectory()) return f === 'types' || f === 'node_modules' || f === 'public' ? [] : files(path)
  return /\.(vue|ts)$/.test(f) ? [path] : []
})
const sources = [...files('app'), ...files('layers')].map((path) => ({ path: relative('.', path), text: readFileSync(join(root, path), 'utf8') }))

/** Reads that follow nothing, each with its reason. Take a line out when the file becomes live. */
const STILL: Record<string, string> = {
  'app/components/AppNotFound.vue': 'one search, when a page does not exist',
  'app/composables/useApi.ts': 'the client',
  'app/composables/useServerSearch.ts': 'an answer to what somebody typed',
  'app/composables/useTeams.ts': 'useLiveData reads the shared list again',
  'app/composables/useTrikStatus.ts': 'asked when Help is opened',
  'app/composables/useWhatsAppNumbers.ts': 'useLiveData reads the shared list again',
  'app/composables/useWhatsNew.ts': 'asked when Help is opened',
  'app/stores/notices.ts': 'AppBanners keeps it live',
  'app/stores/session.ts': 'the layout keeps it live',
  'layers/analytics/composables/useReportExport.ts': 'a download',
  'layers/analytics/pages/reports/campaigns/index.vue': 'its report is live; "Load more" adds to it',
  'layers/analytics/pages/results.vue': 'its report is live; the rest is a download',
  'layers/automations/components/AutomationTest.vue': 'somebody picks an example',
  'layers/automations/components/TemplateStep.vue': 'an editor: its choices are read when a number is picked',
  'layers/automations/composables/useAutomationEditor.ts': 'an editor: never replaced under the person who is writing',
  'layers/automations/composables/useAutomations.ts': 'its key is live (LIVE_DATA)',
  'layers/billing/components/OrgInvoices.vue': 'an organisation, across workspaces: read when the page opens',
  'layers/campaigns/components/CampaignFailures.vue': 'read again with the campaign\'s failed count',
  'layers/campaigns/components/ContactConsent.vue': 'read with the customer it belongs to',
  'layers/campaigns/composables/useCampaignDraft.ts': 'an editor: never replaced under the person who is writing',
  'layers/campaigns/pages/campaigns/[id].vue': 'read again with the campaign, which is live',
  'layers/confirmations/components/OrderPowerups.vue': 'a file that is opened',
  'layers/contacts/composables/useCustomers.ts': 'the fields of the filters and of a form',
  'layers/crm/components/CustomerPick.vue': 'an answer to what somebody typed',
  'layers/crm/components/DealDrawer.vue': 'a form over the board, which is live',
  'layers/crm/pages/contacts/deals.vue': 'the board and the list are live; the rest is a link that is opened',
  'layers/crm/pages/contacts/tasks.vue': 'the list is live; the rest is a link that is opened',
  'layers/inbox/components/AssignmentTimeline.vue': 'read again when the chat\'s assignee changes',
  'layers/inbox/components/ChatOrderForm.vue': 'an answer to what somebody typed',
  'layers/inbox/components/ChatOrderSearch.vue': 'an answer to what somebody typed',
  'layers/inbox/components/ChatProducts.vue': 'an answer to what somebody typed',
  'layers/inbox/components/ConversationSourceChip.vue': 'where a chat came from never changes',
  'layers/inbox/components/CustomerPanel.vue': 'read again with the chat\'s orders',
  'layers/inbox/components/MessageAttachment.vue': 'a file never changes; its scan is asked for until it is done',
  'layers/inbox/components/TemplatePicker.vue': 'read when somebody opens it',
  'layers/inbox/composables/useCustomerMerge.ts': 'two customers side by side while somebody decides',
  'layers/inbox/composables/useCustomerSafety.ts': 'asked when a dialog opens',
  'layers/inbox/composables/useOrderExtras.ts': 'read again with the order it belongs to',
  'layers/inbox/composables/useOrderForm.ts': 'a form: never replaced under the person who is typing',
  'layers/orders/components/AddressPlace.vue': 'an answer to what somebody typed',
  'layers/orders/components/KnownCustomer.vue': 'an answer to what somebody typed',
  'layers/orders/components/ProductPicker.vue': 'an answer to what somebody typed',
  'layers/orders/components/ReturnPhotos.vue': 'a photo never changes',
  'layers/orders/components/ReturnRecordDialog.vue': 'an answer to what somebody typed',
  'layers/orders/composables/useOrdersById.ts': 'the labels somebody chose to print',
  'layers/orders/composables/useTrikdRows.ts': 'one count, after the first confirmation',
  'layers/products/components/CollectionsDialog.vue': 'an editor',
  'layers/products/components/ProductDialog.vue': 'an editor',
  'layers/products/composables/useProductPictures.ts': 'pictures, kept for the visit',
  'layers/settings/components/OrgPeople.vue': 'an organisation, across workspaces: read when the page opens',
  'layers/settings/components/ShippingRatePanel.vue': 'the places of a country',
  'layers/settings/components/ShippingRates.vue': 'the places of a country',
  'layers/settings/components/WaTemplateLibrary.vue': 'Trik\'s own ready templates',
  'layers/settings/pages/settings/audit.vue': 'a record of the past, read by date',
  'layers/settings/pages/settings/developers.vue': 'its keys are live (LIVE_DATA)',
  'layers/settings/pages/settings/privacy.vue': 'its keys are live (LIVE_DATA); the rest is a download',
  'layers/settings/pages/settings/team-hours.vue': 'a form: never replaced under the person who is typing',
  'layers/team/components/OwnQuality.vue': 'a month\'s reviews, read when the page opens',
  'layers/team/pages/reports/agents/quality.vue': 'a month\'s reviews, read when the page opens',
}
/** Reads by the clock, each with its reason. */
const BY_THE_CLOCK: Record<string, string> = { 'app/composables/useShopperPage.ts': 'a shop\'s customer has no account and no live connection' }
const LISTENS = /\buseLive\(|\buseLiveCounts\(|\bonRealtime\(/
/** What is read inside useAsyncData, useReport or useCursorPages has its own rule. */
const asksItself = (text: string): boolean => {
  const covered = [...text.matchAll(/\b(useAsyncData|useReport|useReportExtra|useCursorPages|useNamed)(?:<[^(]*>)?\(/g)].map((m) => {
    let depth = 0
    for (let i = m.index! + m[0].length - 1; i < text.length; i++) {
      if (text[i] === '(') depth++
      else if (text[i] === ')' && --depth === 0) return [m.index!, i] as const
    }
    return [m.index!, text.length] as const
  })
  return [...text.matchAll(/\.GET\('/g)].some((m) => !covered.some(([a, b]) => m.index! > a && m.index! < b))
}

describe('every list and number on the screen is live, or says why not', () => {
  it('each useAsyncData key', () => {
    const unknown: string[] = []
    let seen = 0
    for (const { path, text } of sources) {
      for (const m of text.matchAll(/useAsyncData\(\s*(?:\(\)\s*=>\s*)?(?:`([^`$]*)|'([^']*)')/g)) {
        seen++
        const key = (m[1] ?? m[2] ?? '').replace(/:$/, '')
        if (!liveDataName(key)) unknown.push(`${path}: ${key}`)
      }
      expect(text.match(/useAsyncData\(/g)?.length ?? 0, path).toBe([...text.matchAll(/useAsyncData\(\s*(?:\(\)\s*=>\s*)?[`']/g)].length + (/export function useLiveData/.test(text) || /^\s*\*.*useAsyncData\(/m.test(text) ? (text.match(/useAsyncData\(/g)?.length ?? 0) : 0))
    }
    expect(seen).toBeGreaterThan(90)
    expect(unknown, 'say in app/utils/liveData.ts which areas they follow, or why they stand still').toEqual([])
  })

  it('each file that asks by itself', () => {
    const silent = sources.filter(({ path, text }) => asksItself(text) && !LISTENS.test(text) && !STILL[path]).map((f) => f.path)
    expect(silent, 'use useLive(area, read), or say why not in STILL').toEqual([])
    const needless = Object.keys(STILL).filter((path) => { const f = sources.find((s) => s.path === path); return !f || !asksItself(f.text) || LISTENS.test(f.text) })
    expect(needless, 'these are live now, or gone: take them out of STILL').toEqual([])
  })

  it('names only areas the API has', () => {
    const config = readFileSync(join(root, '../api/config/live.php'), 'utf8')
    const areas = new Set([...config.slice(config.indexOf("'areas' => ["), config.indexOf("'tables' => [")).matchAll(/^ {8}'([a-z_]+)' =>/gm)].map((m) => m[1]!))
    expect(areas.size).toBeGreaterThan(30)
    // on the person's own channel (Live::person)
    const known = new Set([...areas, 'access', 'support'])
    const used = [...Object.values(LIVE_DATA).flatMap((l) => ('areas' in l ? [...l.areas] : [])),
      ...sources.flatMap(({ text }) => [...text.matchAll(/useLive\((\[[^\]]*\]|'[a-z_]+')/g)].flatMap((m) => [...m[1]!.matchAll(/'([a-z_]+)'/g)].map((x) => x[1]!))),
      ...sources.flatMap(({ text }) => [...text.matchAll(/areas: \[([^\]]*)\]/g)].flatMap((m) => [...m[1]!.matchAll(/'([a-z_]+)'/g)].map((x) => x[1]!)))]
    expect([...new Set(used)].filter((a) => !known.has(a))).toEqual([])
    // an area nobody listens to is work for nothing
    expect([...areas].filter((a) => !used.includes(a) && !['duplicates', 'quality'].includes(a))).toEqual([])
  })

  it('has no reads by the clock beside the live connection', () => {
    const polls = sources.filter(({ path, text }) => /setInterval\([^\n]*(?:refresh|load|reload)\(/.test(text) && !path.startsWith('layers/ui/') && !BY_THE_CLOCK[path]).map((f) => f.path)
    expect(polls, 'useLive polls by itself while there is no connection').toEqual([])
  })
})
