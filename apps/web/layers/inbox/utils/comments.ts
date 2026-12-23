/**
 * The comments inbox (W16): comments on the workspace's Facebook and Instagram posts, their one public reply and one
 * private message, and the rules that answer by themselves. Pure parts, tested in tests/unit/comments.spec.ts;
 * `useComments.ts` talks to the API.
 */
import type { components } from '~/types/api'
import { toWesternDigits } from '../../ui/utils/format'

export type ChannelComment = components['schemas']['ChannelComment']
export type CommentRule = components['schemas']['CommentRule']
export type ChannelAccount = components['schemas']['ChannelAccount']
export type CommentStatus = 'open' | 'done' | 'all'
export type CommentChannel = 'facebook' | 'instagram'
export type ReplyMode = 'public' | 'private'

/** The API's limits (Channels module: CommentController, Comments, CommentRules). */
export const COMMENT_TEXT_MAX = 1000
export const PRIVATE_REPLY_DAYS = 7
export const RULE_LIMITS = { rules: 50, name: 80, keywords: 20, keyword: 60, posts: 50, replies: 5, reply: 1000, position: 1000 } as const

const DAY = 86_400_000

// ---------- the queue ----------

export interface CommentFilters { status: CommentStatus; channel: CommentChannel | null; account: string | null; post: string | null }

export const isCommentStatus = (v: unknown): v is CommentStatus => v === 'open' || v === 'done' || v === 'all'
export const isCommentChannel = (v: unknown): v is CommentChannel => v === 'facebook' || v === 'instagram'
const one = (v: unknown): string | null => (typeof v === 'string' && v.trim() ? v.trim() : null)

/** The filters as the URL holds them (?s= status, ?ch= channel, ?acc= account, ?post= post). Anything else is dropped. */
export function filtersFromQuery(q: Record<string, unknown>): CommentFilters {
  return { status: isCommentStatus(q.s) ? q.s : 'open', channel: isCommentChannel(q.ch) ? q.ch : null, account: one(q.acc), post: one(q.post) }
}

export function filtersToQuery(f: CommentFilters): Record<string, string | undefined> {
  return { s: f.status === 'open' ? undefined : f.status, ch: f.channel ?? undefined, acc: f.account ?? undefined, post: f.post ?? undefined }
}

/** The query of GET /channels/comments for these filters. */
export function commentQuery(f: CommentFilters): { status: CommentStatus; channel?: CommentChannel; account_id?: string; post_id?: string } {
  return { status: f.status, ...(f.channel ? { channel: f.channel } : {}), ...(f.account ? { account_id: f.account } : {}), ...(f.post ? { post_id: f.post } : {}) }
}

export const narrowed = (f: CommentFilters): boolean => !!(f.channel || f.account || f.post)

/** The comments channel an account kind stands for (a Page's comments are Facebook's). */
export const accountChannel = (kind: string | null | undefined): CommentChannel | null => (kind === 'instagram' ? 'instagram' : kind === 'messenger' ? 'facebook' : null)

/** The accounts comments can come from: connected or not (old comments keep their account), never the website chat. */
export function commentAccounts(accounts: ChannelAccount[]): ChannelAccount[] {
  return accounts.filter((a) => a.id && accountChannel(a.kind) !== null)
}

/** Newest first, as the API orders them (commented_at, then id). */
export function sortComments(list: ChannelComment[]): ChannelComment[] {
  return [...list].sort((a, b) => (b.commented_at ?? '').localeCompare(a.commented_at ?? '') || (b.id ?? '').localeCompare(a.id ?? ''))
}

/**
 * A background refresh of the first page merged into what is loaded: rows that left the filter (answered, marked
 * done) go, rows of later pages stay, and the row someone has open is never taken from under them (`keep`).
 */
export function mergeComments(first: ChannelComment[], loaded: ChannelComment[], keep: string | null = null): ChannelComment[] {
  const ids = new Set(first.map((c) => c.id))
  const oldest = first.at(-1)?.commented_at
  const beyond = loaded.filter((c) => !ids.has(c.id) && ((oldest !== undefined && (c.commented_at ?? '') < oldest) || c.id === keep))
  return sortComments([...first, ...beyond])
}

export type CommentPost = NonNullable<ChannelComment['post']>
export interface PostChoice { id: string; caption: string | null; open: number | null }

/** The posts of the loaded comments, in the order they first appear: all the post filter can offer without a posts API. */
export function postsOf(list: ChannelComment[], extra: string | null = null): PostChoice[] {
  const out = new Map<string, PostChoice>()
  if (extra) out.set(extra, { id: extra, caption: null, open: null })
  for (const c of list) if (c.post_id && !out.get(c.post_id)?.caption) out.set(c.post_id, { id: c.post_id, caption: postTitle(c.post), open: c.post?.open ?? null })
  return [...out.values()]
}

/** What a post is called: the first line of its caption, when Meta said one. */
export function postTitle(post: Pick<CommentPost, 'caption'> | null | undefined): string | null {
  const line = post?.caption?.split('\n').map((l) => l.trim()).find(Boolean)
  return line ? [...line].slice(0, 120).join('') : null
}

/** A post without a caption: its id, shortened to the end that tells posts apart ("…482193"). */
export function shortPostId(id: string | null | undefined): string {
  const s = (id ?? '').trim()
  return s.length > 8 ? `…${s.slice(-6)}` : s
}

// ---------- what a rule did ----------

export type PrivateOutcome = 'sent' | 'repeat' | 'failed'
export type PublicOutcome = 'sent' | 'failed'
export interface RuleOutcome {
  /** `pending`: the rules have not run yet; `none`: no rule matched; `blocked` / `opted-out`: matched, but the commenter must not get an automatic answer. */
  state: 'pending' | 'none' | 'blocked' | 'opted-out' | 'matched'
  private: PrivateOutcome | null
  /** Why the automatic private message did not go, when the API's code says. */
  privateReason: 'rate-limited' | 'recipient-unavailable' | 'disconnected' | null
  public: PublicOutcome | null
}

/**
 * Reads `rule_outcome`. The API writes `no-match`, `blocked`, `opted-out`, `matched` (while the rule runs), then a
 * comma list cut at 20 characters: `private-sent`, `private-repeat` (this person already got one about this post
 * today), `private-<the first 10 characters of a problem code>`, `public-sent`, `public-<code>`. A cut-off
 * `public-` says nothing: the comment's own `public_reply` does.
 */
export function ruleOutcome(raw: string | null | undefined): RuleOutcome {
  const out: RuleOutcome = { state: 'matched', private: null, privateReason: null, public: null }
  if (raw === null || raw === undefined) return { ...out, state: 'pending' }
  if (raw === 'no-match') return { ...out, state: 'none' }
  if (raw === 'blocked' || raw === 'opted-out') return { ...out, state: raw }
  for (const part of raw.split(',')) {
    if (part.startsWith('private-')) {
      const rest = part.slice(8)
      out.private = rest === 'sent' ? 'sent' : rest === 'repeat' ? 'repeat' : 'failed'
      if (out.private === 'failed') out.privateReason = rest.startsWith('reply-rate') ? 'rate-limited' : rest.startsWith('recipient') ? 'recipient-unavailable' : rest.startsWith('channel-') || rest.startsWith('secret-') ? 'disconnected' : null
    } else if (part.startsWith('public-')) {
      const rest = part.slice(7)
      out.public = rest === 'sent' ? 'sent' : rest === '' || 'sent'.startsWith(rest) ? null : 'failed'
    }
  }
  return out
}

export type CommentChipTone = 'ok' | 'warn' | 'bad' | 'info' | 'mute'
export interface CommentChip { id: string; tone: CommentChipTone; key: string; params?: Record<string, string> }

/**
 * The chips under a comment in the list, most useful first: what went out, what still needs a person, why a rule
 * stayed quiet. `ruleName`: the name of the comment's rule when the rules are loaded.
 */
export function commentChips(c: ChannelComment, ruleName: string | null = null): CommentChip[] {
  const o = ruleOutcome(c.rule_outcome)
  const chips: CommentChip[] = []
  if (c.private_reply) chips.push({ id: 'private', tone: 'ok', key: 'privateSent' })
  else if (o.private === 'failed') chips.push({ id: 'private', tone: 'bad', key: 'privateFailed' })
  if (c.public_reply) chips.push({ id: 'public', tone: 'ok', key: 'publicSent' })
  else if (o.public === 'failed') chips.push({ id: 'public', tone: 'bad', key: 'publicFailed' })
  else if (c.private_reply && c.status === 'open') chips.push({ id: 'public', tone: 'warn', key: 'needsPublic' })
  if (o.state === 'blocked' || o.state === 'opted-out') chips.push({ id: 'refused', tone: 'bad', key: o.state === 'blocked' ? 'blocked' : 'optedOut' })
  if (o.private === 'repeat') chips.push({ id: 'repeat', tone: 'mute', key: 'repeat' })
  if (c.hidden) chips.push({ id: 'hidden', tone: 'mute', key: 'hidden' })
  if (c.parent_id) chips.push({ id: 'thread', tone: 'mute', key: 'inThread' })
  if (o.state === 'none' && !c.parent_id) chips.push({ id: 'rule', tone: 'mute', key: 'noRule' })
  else if (c.rule_id && ruleName && !c.private_reply && !c.public_reply && o.state === 'matched' && o.private !== 'failed' && o.public !== 'failed') chips.push({ id: 'rule', tone: 'info', key: 'rule', params: { name: ruleName } })
  return chips
}

// ---------- answering ----------

/** How long Meta still allows the one private message (7 days from the comment). */
export function privateWindow(commentedAt: string | null | undefined, now: number = Date.now()): { open: boolean; days: number; hours: number } {
  const at = commentedAt ? new Date(commentedAt).getTime() : Number.NaN
  if (Number.isNaN(at)) return { open: false, days: 0, hours: 0 }
  const left = at + PRIVATE_REPLY_DAYS * DAY - now
  return left <= 0 ? { open: false, days: 0, hours: 0 } : { open: true, days: Math.floor(left / DAY), hours: Math.max(1, Math.ceil(left / 3_600_000)) }
}

export type ModeState = 'open' | 'sent' | 'closed'

/** Whether each kind of answer can still go: one public reply and one private message per comment, the latter within 7 days. */
export function replyModes(c: ChannelComment, now: number = Date.now()): Record<ReplyMode, ModeState> {
  return { public: c.public_reply ? 'sent' : 'open', private: c.private_reply ? 'sent' : privateWindow(c.commented_at, now).open ? 'open' : 'closed' }
}

/** The mode the reply box opens in: the one asked for when it is open, else the other, else none (both are used up). */
export function pickMode(modes: Record<ReplyMode, ModeState>, wanted: ReplyMode = 'public'): ReplyMode | null {
  const other: ReplyMode = wanted === 'public' ? 'private' : 'public'
  return modes[wanted] === 'open' ? wanted : modes[other] === 'open' ? other : null
}

/** What can be sent: trimmed, not empty, at most 1,000 characters (counted as the API counts them). */
export function replyText(text: string): string | null {
  const t = text.trim()
  return t && [...t].length <= COMMENT_TEXT_MAX ? t : null
}

/** The texts the comment's rule offers for this kind of answer ("From the rule:"). */
export function suggestedReplies(rule: CommentRule | null | undefined, mode: ReplyMode): string[] {
  if (!rule) return []
  return mode === 'public' ? (rule.public_replies ?? []).filter(Boolean) : rule.private_reply ? [rule.private_reply] : []
}

/** Problem codes the comments screen has its own words for (i18n `comments.errors.<code>`). */
export const COMMENT_ERRORS = [
  'comment-replied', 'private-reply-sent', 'private-reply-window-closed', 'reply-rate-limited', 'meta-no-answer', 'meta-unavailable',
  'meta-not-configured', 'meta-refused', 'channel-disconnected', 'channel-token-invalid', 'secret-unreadable', 'recipient-unavailable',
  'window-closed', 'comment-rule-limit', 'feature-disabled',
] as const

export function commentErrorKey(code: string | null | undefined): string | null {
  return (COMMENT_ERRORS as readonly string[]).includes(code ?? '') ? `comments.errors.${code}` : null
}

/** A refusal that changes what the comment allows: the screen reloads it (someone else answered, the window shut). */
export const staleAfter = (code: string): boolean => code === 'comment-replied' || code === 'private-reply-sent' || code === 'private-reply-window-closed' || code === 'meta-no-answer' || code === 'not-found'

/** Minutes to wait, rounded up, from a Retry-After in seconds (at least 1). */
export const waitMinutes = (seconds: number | undefined): number | null => (seconds === undefined ? null : Math.max(1, Math.ceil(seconds / 60)))

/** Why a load failed, as the state the page shows instead of the list. */
export function loadProblem(p: { status: number; code: string } | null | undefined, online = true): 'feature-off' | 'permission' | 'suspended' | 'offline' | 'error' | null {
  if (!p) return null
  if (p.status === 423) return 'suspended'
  if (p.code === 'feature-disabled') return 'feature-off'
  if (p.status === 403) return 'permission'
  if (p.status === 0 && !online) return 'offline'
  return 'error'
}

/** How the channels feature shows when both flags are read: the better of Instagram's and Messenger's. */
export function channelsView(views: string[]): 'on' | 'locked' | 'coming_soon' | 'hidden' {
  for (const v of ['on', 'locked', 'coming_soon'] as const) if (views.includes(v)) return v
  return 'hidden'
}

// ---------- rules ----------

/** The rules in the order they are tried (position, then id: the API's order). */
export function sortRules(rules: CommentRule[]): CommentRule[] {
  return [...rules].sort((a, b) => (a.position ?? 0) - (b.position ?? 0) || (a.id ?? '').localeCompare(b.id ?? ''))
}

export type RuleAction = 'both' | 'private' | 'public' | 'none'
export const ruleAction = (r: Pick<CommentRule, 'private_reply' | 'public_replies'>): RuleAction => {
  const priv = !!r.private_reply
  const pub = (r.public_replies ?? []).length > 0
  return priv && pub ? 'both' : priv ? 'private' : pub ? 'public' : 'none'
}

/**
 * Moving a rule one place up or down. Positions are plain numbers the API sorts by, so the new order is written as
 * 0, 1, 2…: `patches` holds only the rules whose position changes. Null when the rule cannot move that way.
 */
export function moveRule(rules: CommentRule[], id: string, delta: 1 | -1): { order: CommentRule[]; patches: { id: string; position: number }[] } | null {
  const order = sortRules(rules)
  const from = order.findIndex((r) => r.id === id)
  const to = from + delta
  if (from < 0 || to < 0 || to >= order.length) return null
  const [moved] = order.splice(from, 1)
  order.splice(to, 0, moved!)
  const patches = order.flatMap((r, i) => (r.position === i || !r.id ? [] : [{ id: r.id, position: i }]))
  return { order: order.map((r, i) => ({ ...r, position: i })), patches }
}

/** The position a new rule takes: after the last one (it is tried last), inside what the API accepts. */
export function nextPosition(rules: CommentRule[]): number {
  return Math.min(RULE_LIMITS.position, rules.reduce((max, r) => Math.max(max, (r.position ?? 0) + 1), 0))
}

export interface RuleForm { name: string; account: string; keywords: string; posts: string; privateReply: string; publicReplies: string[]; active: boolean }

export const emptyRuleForm = (): RuleForm => ({ name: '', account: '', keywords: '', posts: '', privateReply: '', publicReplies: [''], active: true })

export function ruleToForm(r: CommentRule): RuleForm {
  return {
    name: r.name ?? '', account: r.account_id ?? '', keywords: (r.keywords ?? []).join(', '), posts: (r.post_ids ?? []).join('\n'),
    privateReply: r.private_reply ?? '', publicReplies: (r.public_replies ?? []).length ? [...(r.public_replies ?? [])] : [''], active: r.active !== false,
  }
}

/** A typed list (commas, Arabic commas, semicolons or new lines) as trimmed, unique entries. */
export function splitList(text: string): string[] {
  const out: string[] = []
  for (const part of text.split(/[,،;؛\n]/)) {
    const v = part.trim().replace(/\s+/g, ' ')
    if (v && !out.includes(v)) out.push(v)
  }
  return out
}

/** Post ids as typed: digits may come from an Arabic keyboard. */
export const postIds = (text: string): string[] => splitList(toWesternDigits(text)).map((p) => p.replace(/\s+/g, ''))

export type RuleField = 'name' | 'keywords' | 'posts' | 'privateReply' | 'publicReplies'
export type RuleErrors = Partial<Record<RuleField, 'required' | 'tooLong' | 'tooMany' | 'invalid' | 'noAction'>>

/** The same checks the API makes (CommentController::ruleRules), so a mistake is shown next to its field before sending. */
export function validateRule(f: RuleForm): RuleErrors {
  const errors: RuleErrors = {}
  const name = f.name.trim()
  if (!name) errors.name = 'required'
  else if ([...name].length > RULE_LIMITS.name) errors.name = 'tooLong'
  const words = splitList(f.keywords)
  if (words.length > RULE_LIMITS.keywords) errors.keywords = 'tooMany'
  else if (words.some((w) => [...w].length > RULE_LIMITS.keyword)) errors.keywords = 'tooLong'
  const posts = postIds(f.posts)
  if (posts.length > RULE_LIMITS.posts) errors.posts = 'tooMany'
  else if (posts.some((p) => !/^[0-9_]{1,100}$/.test(p))) errors.posts = 'invalid'
  const priv = f.privateReply.trim()
  const pub = f.publicReplies.map((r) => r.trim()).filter(Boolean)
  if ([...priv].length > RULE_LIMITS.reply) errors.privateReply = 'tooLong'
  if (pub.length > RULE_LIMITS.replies) errors.publicReplies = 'tooMany'
  else if (pub.some((r) => [...r].length > RULE_LIMITS.reply)) errors.publicReplies = 'tooLong'
  if (!priv && !pub.length) errors.privateReply = 'noAction'
  return errors
}

export interface RuleBody { name: string; account_id: string | null; keywords: string[]; post_ids: string[]; private_reply: string | null; public_replies: string[]; active: boolean }

/** The request body of a rule. `keepAccount`: the accounts could not be listed, so the rule's account stays as it is. */
export function ruleBody(f: RuleForm, keepAccount = false): RuleBody | Omit<RuleBody, 'account_id'> {
  const body = {
    name: f.name.trim(), keywords: splitList(f.keywords), post_ids: postIds(f.posts), private_reply: f.privateReply.trim() || null,
    public_replies: [...new Set(f.publicReplies.map((r) => r.trim()).filter(Boolean))], active: f.active,
  }
  return keepAccount ? body : { ...body, account_id: f.account || null }
}

/** Which of our fields a 422's `errors` map points at (`keywords.3` → keywords). */
export function ruleServerErrors(errors: Record<string, string[]> | undefined): RuleErrors {
  const map: Record<string, RuleField> = { name: 'name', keywords: 'keywords', post_ids: 'posts', private_reply: 'privateReply', public_replies: 'publicReplies' }
  const out: RuleErrors = {}
  for (const key of Object.keys(errors ?? {})) {
    const field = map[key.split('.')[0] ?? '']
    if (field) out[field] ??= 'invalid'
  }
  return out
}
