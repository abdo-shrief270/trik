import type { components } from '~/types/api'
import type { ApiProblem } from '~/utils/problem'
import type { ChipTone } from '../../ui/utils/kit'
import type { AttributeDefinition, ContactProfile } from '../../contacts/utils/customers'

/**
 * Pure logic of "review and merge two customers, and undo" (W63, #273): what a merge keeps, what it warns about,
 * the state of a past merge. The API decides what is kept (`ContactMerges::merge`); this file only says it ahead
 * of the request, from the two profiles, with the same rules:
 *
 * - the customer that stays keeps their phone and everything the team typed, and blanks (name, email, language,
 *   custom fields, the block, the team's flag) are filled from the other one;
 * - an opt-out always carries over, an opt-in never does;
 * - orders, chats, notes, deals and tasks move over; the two conversations become one.
 */
export type CrmCustomer = components['schemas']['CrmCustomer']
export type DuplicatePair = components['schemas']['DuplicatePair']
export type ContactMerge = components['schemas']['ContactMerge']
export type MergeResult = components['schemas']['ContactMergeResult']
export type DuplicateReason = DuplicatePair['reasons'][number]
export type PairStatus = DuplicatePair['status']
/** One of a customer's possible duplicates (GET /contacts/{contact}/duplicates). */
export interface DuplicateCandidate { contact: CrmCustomer; reasons: DuplicateReason[]; score: number }

/** The permission and the feature every merge control needs (the API checks both again). */
export const MERGE_PERMISSION = 'contacts.contacts.merge'
export const MERGE_FEATURE = 'crm'
/** How long a merge can be undone when the API has not said yet (`CONTACTS_MERGE_UNDO_HOURS`). */
export const MERGE_UNDO_HOURS = 24

const REASON_ORDER: readonly DuplicateReason[] = ['phone', 'email', 'name']
/** Reasons in a fixed order (phone, email, name), known ones only. */
export function sortReasons(reasons: readonly string[] | null | undefined): DuplicateReason[] {
  return REASON_ORDER.filter((r) => (reasons ?? []).includes(r))
}
/** The same phone is the strong reason (the drawing's indigo chip); the others are neutral. */
export const reasonTone = (reason: DuplicateReason): ChipTone => (reason === 'phone' ? 'info' : 'mute')
/** A match score as a share of the bar, whatever the API sends. */
export function scoreValue(score: number | null | undefined): number {
  return Number.isFinite(score) ? Math.max(0, Math.min(100, Math.round(score as number))) : 0
}

/** Merge and undo refusals the screens have their own words for (`customerSafety.errors.<key>`). */
const MERGE_ERRORS: Readonly<Record<string, string>> = {
  'merge-same-contact': 'sameContact',
  'contact-merged': 'alreadyMerged',
  'merge-not-found': 'mergeNotFound',
  'merge-undone': 'alreadyUndone',
  'merge-undo-expired': 'undoExpired',
  'merge-undo-blocked': 'undoBlocked',
  'merge-undo-new-conversation': 'undoNewConversation',
  'scan-recently': 'scanRecently',
}
/** The i18n key of a merge refusal, or null when the general message for its status is the right one. */
export function mergeErrorKey(problem: Pick<ApiProblem, 'code' | 'status'> | null | undefined): string | null {
  if (!problem) return null
  const known = MERGE_ERRORS[problem.code]
  if (known) return `customerSafety.errors.${known}`
  // a customer that is gone (merged or erased by someone else a moment ago)
  if (problem.status === 404) return 'customerSafety.errors.gone'
  if (problem.status === 422) return 'customerSafety.errors.notACustomer'
  return null
}
/** A refusal after which the pair is no longer worth showing (someone else decided it). */
export const mergeIsStale = (problem: Pick<ApiProblem, 'code' | 'status'> | null | undefined): boolean =>
  !!problem && (problem.code === 'contact-merged' || problem.status === 404)

// ---- who keeps the profile -------------------------------------------------------------------------------------------

const blank = (v: unknown): boolean => v === null || v === undefined || v === ''
const orderCount = (p: ContactProfile): number | null => p.value?.counts.orders ?? null

/**
 * Which of two customers should keep the profile by default: the one with more orders, then the one known for
 * longer, then the first. Only a suggestion: "Swap" turns it around.
 */
export function suggestKeeper(a: ContactProfile, b: ContactProfile): 'a' | 'b' {
  const [oa, ob] = [orderCount(a), orderCount(b)]
  if (oa !== null && ob !== null && oa !== ob) return oa > ob ? 'a' : 'b'
  const [fa, fb] = [Date.parse(a.first_seen_at ?? ''), Date.parse(b.first_seen_at ?? '')]
  if (Number.isFinite(fa) && Number.isFinite(fb) && fa !== fb) return fa < fb ? 'a' : 'b'
  if (Number.isFinite(fa) !== Number.isFinite(fb)) return Number.isFinite(fa) ? 'a' : 'b'
  return 'a'
}

// ---- the comparison --------------------------------------------------------------------------------------------------

export type ConsentStatus = 'granted' | 'revoked' | 'none'
export type MergeRowId = 'name' | 'phone' | 'email' | 'language' | 'since' | 'orders' | 'conversations' | 'marketing' | 'utility' | 'flags' | 'blocked' | `attr:${string}`
/** Where the value after the merge comes from: the keeper, filled from the other one, both added up, or neither. */
export type MergeOrigin = 'keeper' | 'filled' | 'combined' | 'carried' | 'none'
export type MergeNote = 'phoneAlso' | 'filled' | 'folded' | 'optOutCarries' | 'optInStays' | 'blockCarries' | 'flagCarries' | 'flagsRecounted'

export interface OrdersCell { orders: number; open: number }
export interface FlagsCell { codes: string[]; manual: boolean }
export type MergeValue = string | number | boolean | OrdersCell | FlagsCell | ConsentStatus | null

export interface MergeRow {
  id: MergeRowId
  /** A custom field's definition (rows `attr:<key>`). */
  attribute?: AttributeDefinition
  keeper: MergeValue
  other: MergeValue
  after: MergeValue
  origin: MergeOrigin
  note?: MergeNote
  /** The two profiles disagree, or the merge changes what the keeper has: worth showing on a phone. */
  differs: boolean
}

function consentOf(p: ContactProfile, purpose: 'marketing' | 'utility'): { status: ConsentStatus; at: string | null } | null {
  if (!p.consent) return null
  const state = p.consent.states.find((s) => s.purpose === purpose && s.channel === 'whatsapp')
  return { status: (state?.status ?? 'none') as ConsentStatus, at: state?.changed_at ?? null }
}
const flagsOf = (p: ContactProfile): FlagsCell => ({ codes: p.flags.map((f) => f.code), manual: p.flags.some((f) => f.code === 'manual') })
const same = (a: unknown, b: unknown): boolean => (blank(a) && blank(b)) || String(a) === String(b)

/** A field the merge fills when the keeper has none. */
function fillRow(id: MergeRowId, keeper: string | number | null | undefined, other: string | number | null | undefined, attribute?: AttributeDefinition): MergeRow {
  const filled = blank(keeper) && !blank(other)
  return {
    id, attribute,
    keeper: blank(keeper) ? null : keeper!,
    other: blank(other) ? null : other!,
    after: filled ? other! : blank(keeper) ? null : keeper!,
    origin: filled ? 'filled' : blank(keeper) ? 'none' : 'keeper',
    note: filled ? 'filled' : undefined,
    differs: !same(keeper, other),
  }
}

/**
 * The two profiles side by side and what the customer looks like after the merge, row by row. Rows the viewer's
 * role cannot see (orders without `orders.orders.view`, consent without `contacts.consent.view`) are left out, and
 * so is a custom field neither of them has. Masked phones and emails pass through as the API sent them.
 */
export function mergeRows(keeper: ContactProfile, other: ContactProfile, defs: readonly AttributeDefinition[] = []): MergeRow[] {
  const rows: MergeRow[] = []
  rows.push({
    id: 'phone', keeper: keeper.phone, other: other.phone, after: keeper.phone, origin: 'keeper',
    note: blank(other.phone) || same(keeper.phone, other.phone) ? undefined : 'phoneAlso', differs: !same(keeper.phone, other.phone),
  })
  rows.push(fillRow('name', keeper.name, other.name))
  rows.push(fillRow('email', keeper.email, other.email))
  if (!blank(keeper.language) || !blank(other.language)) rows.push(fillRow('language', keeper.language, other.language))
  for (const def of defs) {
    const [k, o] = [keeper.attributes?.[def.key], other.attributes?.[def.key]] as [string | number | null | undefined, string | number | null | undefined]
    if (blank(k) && blank(o)) continue
    rows.push(fillRow(`attr:${def.key}`, k, o, def))
  }
  rows.push({ id: 'since', keeper: keeper.first_seen_at ?? null, other: other.first_seen_at ?? null, after: keeper.first_seen_at ?? null, origin: 'keeper', differs: !same(keeper.first_seen_at, other.first_seen_at) })

  if (keeper.value && other.value) {
    const k: OrdersCell = { orders: keeper.value.counts.orders, open: keeper.value.counts.open }
    const o: OrdersCell = { orders: other.value.counts.orders, open: other.value.counts.open }
    rows.push({ id: 'orders', keeper: k, other: o, after: { orders: k.orders + o.orders, open: k.open + o.open }, origin: o.orders ? 'combined' : 'keeper', differs: o.orders > 0 })
  }

  const [kc, oc] = [keeper.conversations.length, other.conversations.length]
  rows.push({ id: 'conversations', keeper: kc, other: oc, after: kc + oc > 0 ? 1 : 0, origin: kc && oc ? 'combined' : oc ? 'carried' : kc ? 'keeper' : 'none', note: kc && oc ? 'folded' : undefined, differs: oc > 0 })

  for (const purpose of ['marketing', 'utility'] as const) {
    const [k, o] = [consentOf(keeper, purpose), consentOf(other, purpose)]
    if (!k || !o) continue
    // the plain "service messages" row only matters when someone said something about it
    if (purpose === 'utility' && k.status === 'none' && o.status === 'none') continue
    const carries = o.status === 'revoked' && k.status !== 'revoked'
    rows.push({
      id: purpose, keeper: k.status, other: o.status, after: carries ? 'revoked' : k.status, origin: carries ? 'carried' : 'keeper',
      note: carries ? 'optOutCarries' : o.status === 'granted' && k.status !== 'granted' ? 'optInStays' : undefined, differs: k.status !== o.status,
    })
  }

  const [kf, of] = [flagsOf(keeper), flagsOf(other)]
  if (kf.codes.length || of.codes.length) {
    const carries = !kf.manual && of.manual
    const risk = [...kf.codes, ...of.codes].some((c) => c !== 'manual')
    rows.push({
      id: 'flags', keeper: kf, other: of, after: { codes: [...new Set([...kf.codes, ...(carries ? ['manual'] : [])])], manual: kf.manual || of.manual },
      origin: carries ? 'carried' : 'keeper', note: carries ? 'flagCarries' : risk ? 'flagsRecounted' : undefined, differs: kf.codes.join() !== of.codes.join(),
    })
  }

  if (keeper.blocked || other.blocked) {
    const carries = !keeper.blocked && !!other.blocked
    rows.push({ id: 'blocked', keeper: !!keeper.blocked, other: !!other.blocked, after: true, origin: carries ? 'carried' : 'keeper', note: carries ? 'blockCarries' : undefined, differs: !!keeper.blocked !== !!other.blocked })
  }
  return rows
}

/** The rows a phone shows first ("differences only"), and how many are the same on both. */
export function mergeDifferences(rows: readonly MergeRow[]): { differing: MergeRow[]; same: MergeRow[] } {
  return { differing: rows.filter((r) => r.differs), same: rows.filter((r) => !r.differs) }
}

/** What the person must know before they confirm: the merge changes who gets messages. */
export type MergeWarning = { code: 'optOut'; purpose: 'marketing' | 'utility'; at: string | null } | { code: 'blockCarries' }
export function mergeWarnings(keeper: ContactProfile, other: ContactProfile): MergeWarning[] {
  const out: MergeWarning[] = []
  for (const purpose of ['marketing', 'utility'] as const) {
    const [k, o] = [consentOf(keeper, purpose), consentOf(other, purpose)]
    if (k && o && o.status === 'revoked' && k.status !== 'revoked') out.push({ code: 'optOut', purpose, at: o.at })
  }
  if (!keeper.blocked && other.blocked) out.push({ code: 'blockCarries' })
  return out
}

// ---- past merges -----------------------------------------------------------------------------------------------------

export type MergeState = 'undoable' | 'expired' | 'undone'
/** Where a merge stands now. The API's `can_undo` was true when the list was read; the clock may have passed it since. */
export function mergeState(merge: Pick<ContactMerge, 'can_undo' | 'undo_until' | 'undone_at'>, now: number = Date.now()): MergeState {
  if (merge.undone_at) return 'undone'
  const until = Date.parse(merge.undo_until)
  return merge.can_undo && Number.isFinite(until) && until > now ? 'undoable' : 'expired'
}
/** Whole hours left to undo (at least 1 while it can still be undone); 0 when the time has passed. */
export function undoHoursLeft(undoUntil: string | null | undefined, now: number = Date.now()): number {
  const until = Date.parse(undoUntil ?? '')
  if (!Number.isFinite(until) || until <= now) return 0
  return Math.max(1, Math.round((until - now) / 3_600_000))
}

// ---- walking the list of pairs ---------------------------------------------------------------------------------------

/** The pair to review after the one at `index` left the list (merged, or "not the same"): the next, else the last. */
export function pairAfter<T extends { id: string }>(pairs: readonly T[], removedId: string): string | null {
  const index = pairs.findIndex((p) => p.id === removedId)
  const rest = pairs.filter((p) => p.id !== removedId)
  if (!rest.length) return null
  return (rest[index === -1 ? 0 : Math.min(index, rest.length - 1)] as T).id
}
/** The pair before or after the current one, staying inside the list. */
export function pairBeside<T extends { id: string }>(pairs: readonly T[], currentId: string | null, by: -1 | 1): string | null {
  if (!pairs.length) return null
  const index = pairs.findIndex((p) => p.id === currentId)
  if (index === -1) return (pairs[0] as T).id
  return (pairs[Math.max(0, Math.min(pairs.length - 1, index + by))] as T).id
}
/** A pair both of whose customers still exist (a contact erased since the scan comes back without a name or phone). */
export const pairIsWhole = (pair: Pick<DuplicatePair, 'contacts'>): boolean => pair.contacts.length === 2 && pair.contacts.every((c) => !!c?.id)
/** A customer's possible duplicates as pairs with them first (the chat's dialog reviews them like the page does). */
export function candidatePairs(contact: CrmCustomer, candidates: readonly DuplicateCandidate[]): { id: string; contacts: [CrmCustomer, CrmCustomer]; reasons: DuplicateReason[]; score: number }[] {
  return candidates
    .filter((c) => !!c.contact?.id && c.contact.id !== contact.id)
    .map((c) => ({ id: c.contact.id, contacts: [contact, c.contact] as [CrmCustomer, CrmCustomer], reasons: sortReasons(c.reasons), score: scoreValue(c.score) }))
    .sort((a, b) => b.score - a.score)
}
