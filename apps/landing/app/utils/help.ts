import type { GuideSearchEntry } from '~~/modules/help/types'

/**
 * The Help Center's own logic: how the guides are grouped on /help, and the search that runs in the browser over
 * the index built from docs/guides (modules/help). Pure, so tests/unit/help.spec.ts covers it.
 */
export const HELP_CATEGORIES = [
  { id: 'start', guides: ['getting-started', 'guided-setup'] },
  { id: 'daily', guides: ['inbox', 'quick-replies', 'comments', 'notifications', 'command-bar'] },
  { id: 'orders', guides: ['confirmation-board', 'call-queue', 'orders', 'courier-labels', 'returns', 'shipping-updates', 'address-capture', 'products'] },
  { id: 'confirmation', guides: ['confirmation-rules', 'payments', 'refusal-risk'] },
  { id: 'customers', guides: ['customers', 'segments', 'deals', 'tasks'] },
  { id: 'campaigns', guides: ['campaigns', 'automations', 'ai-agent', 'chat-links'] },
  { id: 'reports', guides: ['results', 'reports', 'profit', 'ad-results', 'courier-report', 'costs-and-budget'] },
  { id: 'whatsapp', guides: ['connect-whatsapp', 'own-meta-app', 'pay-meta', 'message-templates'] },
  { id: 'store', guides: ['connect-store', 'custom-store-api', 'developer-api'] },
  { id: 'team', guides: ['team-and-roles', 'team-and-hours', 'branches', 'live-team', 'quality-and-targets', 'workspace-settings', 'billing', 'features', 'audit-log'] },
  { id: 'privacy', guides: ['account-security', 'privacy-requests', 'get-support'] },
] as const
export type HelpCategory = (typeof HELP_CATEGORIES)[number]['id']

/** The guides most sellers open first, shown at the top of /help. */
export const HELP_POPULAR = ['getting-started', 'connect-whatsapp', 'confirmation-board', 'inbox'] as const

/** The guide that explains how to reach Trik support. */
export const HELP_SUPPORT_GUIDE = 'get-support'

/**
 * Text as the search compares it: lower case, no Arabic diacritics or tatweel, one form for the letters people type
 * interchangeably (أ إ آ ٱ → ا, ى → ي, ة → ه, ؤ → و, ئ → ي), and Western digits for Arabic-Indic and Persian ones.
 */
export function normalizeSearch(text: string): string {
  return text
    .toLowerCase()
    .replace(/[ً-ٰٟـ]/g, '')
    .replace(/[أإآٱ]/g, 'ا')
    .replace(/ى/g, 'ي')
    .replace(/ة/g, 'ه')
    .replace(/ؤ/g, 'و')
    .replace(/ئ/g, 'ي')
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim()
}

/**
 * Egyptian colloquial words people type, and the word the guides use for it. Applied when searching: a query word
 * matches when the word itself or its guide word is found (the guides are not changed). Written in natural spelling;
 * both sides are normalised like the index.
 */
export const SEARCH_SYNONYMS: Record<string, string[]> = {
  'اقفال': ['إغلاق'],
  'قفل': ['إغلاق'],
  'الاوردر': ['الطلب'],
  'اوردر': ['الطلب', 'طلب'],
  'الأوردر': ['الطلب'],
  'أوردر': ['طلب'],
  'اوردرات': ['الطلبات', 'طلبات'],
  'شحنه': ['الشحن', 'شحنة'],
  'مندوب': ['شركة الشحن'],
  'المندوب': ['شركة الشحن'],
  'كاش': ['الدفع عند الاستلام'],
  'كلاينت': ['العميل'],
}
const SYNONYMS = new Map<string, string[]>()
for (const [word, alts] of Object.entries(SEARCH_SYNONYMS)) {
  const key = normalizeSearch(word)
  SYNONYMS.set(key, [...new Set([...(SYNONYMS.get(key) ?? []), ...alts.map(normalizeSearch)])].filter((a) => a !== key))
}

/** A query word and what else counts for it: the word first, then its guide words. */
export const expandSearchWord = (word: string): string[] => [word, ...(SYNONYMS.get(word) ?? [])]

export interface HelpSearchResult {
  slug: string
  /** The guide's title. */
  title: string
  /** The section that matched: its heading id ('' for the guide as a whole) and heading. */
  sectionId: string
  heading: string
  /** A line of the section that holds one of the words. */
  snippet: string
}

interface PreparedSection { slug: string; title: string; titleN: string; descriptionN: string; id: string; heading: string; headingN: string; text: string; textN: string }
export type HelpSearchIndex = PreparedSection[]

/** Normalise the index once, when it is loaded. One row per section; a guide's description counts as its opening. */
export function prepareHelpSearch(entries: GuideSearchEntry[]): HelpSearchIndex {
  return entries.flatMap((guide) => {
    const titleN = normalizeSearch(guide.title)
    const descriptionN = normalizeSearch(guide.description)
    const rows = [{ id: '', heading: '', text: guide.description }, ...guide.sections.filter((s) => s.id)]
    return rows.map((s) => ({ slug: guide.slug, title: guide.title, titleN, descriptionN, id: s.id, heading: s.heading, headingN: normalizeSearch(s.heading), text: s.text, textN: normalizeSearch(s.text) }))
  })
}

function snippetFor(text: string, words: string[], max = 160): string {
  const lines = text.split('\n').filter(Boolean)
  const line = lines.find((l) => words.some((w) => normalizeSearch(l).includes(w))) ?? lines[0] ?? ''
  return line.length > max ? `${line.slice(0, max).replace(/\s+\S*$/, '')}…` : line
}

/**
 * Sections that hold every word of the query (in the guide's title, the section's heading or its text), best first:
 * a word in the title weighs most, then the heading, then the text. At most two sections per guide.
 */
export function searchHelp(index: HelpSearchIndex, query: string, limit = 10): HelpSearchResult[] {
  const words = normalizeSearch(query).split(' ').filter((w, i, all) => w && all.indexOf(w) === i)
  if (!words.length) return []
  const scored: { row: PreparedSection; score: number }[] = []
  for (const row of index) {
    let score = 0
    for (const word of words) {
      const alts = expandSearchWord(word)
      const inTitle = alts.some((a) => row.titleN.includes(a))
      const inHeading = alts.some((a) => row.headingN.includes(a))
      const inText = alts.some((a) => row.textN.includes(a))
      if (!inTitle && !inHeading && !inText) { score = 0; break }
      // The guide's own row carries the title match; its sections need the word themselves to outrank it.
      score += (inTitle ? (row.id ? 2 : 20) : 0) + (inHeading ? 8 : 0) + (inText ? 3 : 0)
    }
    // The guide named exactly what was typed comes before guides that only mention it.
    if (score && !row.id && row.titleN === words.join(' ')) score += 10
    if (score) scored.push({ row, score })
  }
  scored.sort((a, b) => b.score - a.score)
  const perGuide = new Map<string, number>()
  const results: HelpSearchResult[] = []
  for (const { row } of scored) {
    const n = perGuide.get(row.slug) ?? 0
    if (n >= 2) continue
    perGuide.set(row.slug, n + 1)
    results.push({ slug: row.slug, title: row.title, sectionId: row.id, heading: row.heading, snippet: snippetFor(row.text, words.flatMap(expandSearchWord)) })
    if (results.length >= limit) break
  }
  return results
}
