/**
 * Social channels (S11) and website chat (S12): pure logic, tested in tests/unit/socialSettings.spec.ts.
 */
import type { components } from '~/types/api'

export type ChannelAccount = components['schemas']['ChannelAccount']
export type CommentRule = components['schemas']['CommentRule']
export type MetaSession = components['schemas']['MetaConnectSession']
export type MetaPage = components['schemas']['MetaPage']

export const RULE_LIMITS = { rules: 50, name: 80, keywords: 20, keyword: 60, posts: 50, privateReply: 1000, publicReplies: 5, publicReply: 1000 } as const

export interface RuleForm { name: string; account: string; keywords: string[]; posts: string[]; privateReply: string; publicReplies: string[]; active: boolean }
export const ruleForm = (r: CommentRule | null): RuleForm => ({
  name: r?.name ?? '', account: r?.account_id ?? '', keywords: [...(r?.keywords ?? [])], posts: [...(r?.post_ids ?? [])],
  privateReply: r?.private_reply ?? '', publicReplies: [...(r?.public_replies ?? [])], active: r?.active ?? true,
})
/** A rule needs a name and something to answer with. */
export function ruleErrors(f: RuleForm): Partial<Record<'name' | 'reply', 'required' | 'tooLong'>> {
  const name = f.name.trim()
  return {
    ...(!name ? { name: 'required' as const } : [...name].length > RULE_LIMITS.name ? { name: 'tooLong' as const } : {}),
    ...(!f.privateReply.trim() && !f.publicReplies.some((r) => r.trim()) ? { reply: 'required' as const } : {}),
  }
}
export const ruleBody = (f: RuleForm) => ({
  name: f.name.trim(), account_id: f.account || null, keywords: f.keywords, post_ids: f.posts,
  private_reply: f.privateReply.trim() || null, public_replies: f.publicReplies.map((r) => r.trim()).filter(Boolean), active: f.active,
})

/** Words typed or pasted into a list ("بكام, السعر"): split, trimmed, no repeats, at most `max` of at most `length` characters. */
export function addWords(list: readonly string[], typed: string, max: number, length: number, split: RegExp = /[,،\n]/): string[] {
  const out = [...list]
  for (const w of typed.split(split).map((x) => x.trim()).filter(Boolean)) {
    if (out.length >= max) break
    if ([...w].length <= length && !out.some((x) => x.toLocaleLowerCase() === w.toLocaleLowerCase())) out.push(w)
  }
  return out
}

/** Moving a rule one place up or down: the new order, and only the rules whose position the API must learn. */
export function moveRule(rules: readonly CommentRule[], id: string, by: -1 | 1): { order: CommentRule[]; changed: { id: string; position: number }[] } {
  const order = [...rules]
  const from = order.findIndex((r) => r.id === id)
  const to = from + by
  if (from < 0 || to < 0 || to >= order.length) return { order, changed: [] }
  order.splice(to, 0, ...order.splice(from, 1))
  const changed = order.flatMap((r, position) => (r.id && r.position !== position ? [{ id: r.id, position }] : []))
  return { order: order.map((r, position) => ({ ...r, position })), changed }
}

// ---------- Facebook Login for Business ----------

/** Facebook's own login page for a session whose app is set up with a return address; null when it is not. */
export function metaLoginUrl(launch: MetaSession['launch'], version = 'v24.0'): string | null {
  if (!launch?.app_id || !launch.redirect_uri || !launch.state) return null
  const q = new URLSearchParams({ client_id: launch.app_id, redirect_uri: launch.redirect_uri, state: launch.state, response_type: 'code', ...(launch.config_id ? { config_id: launch.config_id } : {}) })
  return `https://www.facebook.com/${version}/dialog/oauth?${q}`
}

type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null
const KEY = (workspace: string) => `trik.meta.connect.${workspace}`
/** The session this tab started, for Facebook's way back (the state is single use and expires in an hour). */
export function rememberMeta(store: Store, workspace: string, s: { id: string; state: string }): void {
  try { store?.setItem(KEY(workspace), JSON.stringify(s)) } catch { /* the return says it expired */ }
}
/** Only the session this browser started, matched by its state; read once. */
export function takeMeta(store: Store, workspace: string, state: string): { id: string; state: string } | null {
  try {
    const v = JSON.parse(store?.getItem(KEY(workspace)) ?? 'null') as { id?: unknown; state?: unknown } | null
    store?.removeItem(KEY(workspace))
    return v && typeof v.id === 'string' && typeof v.state === 'string' && v.state === state ? { id: v.id, state: v.state } : null
  } catch {
    return null
  }
}
const META_CODES = ['connect-state-invalid', 'connect-expired', 'connect-closed', 'connect-token-invalid', 'connect-failed', 'page-access-removed', 'no-instagram-account', 'account-connected-elsewhere', 'meta-not-configured']
export const metaErrorKey = (code: string | undefined): string | null => (code && META_CODES.includes(code) ? `settingsUi.social.errors.${code}` : null)

// ---------- website chat ----------

export const WIDGET_LIMITS = { widgets: 10, sites: 10, name: 80, greeting: 200 } as const
export interface WidgetForm { name: string; sites: string[]; link: string; greetingAr: string; greetingEn: string; enabled: boolean }
export const widgetForm = (a: ChannelAccount | null): WidgetForm => ({
  name: a?.name ?? '', sites: a?.webchat?.allowed_origins?.length ? [...a.webchat.allowed_origins] : [''], link: a?.webchat?.chat_link_id ?? '',
  greetingAr: a?.webchat?.greeting?.ar ?? '', greetingEn: a?.webchat?.greeting?.en ?? '', enabled: a?.webchat?.enabled ?? true,
})
/** What was typed as a site, as the address the API matches exactly ("shop.com/page" → "https://shop.com"); null when it is not one. */
export function siteOrigin(typed: string): string | null {
  const s = typed.trim()
  if (!s) return null
  try {
    const u = new URL(/^[a-z]+:\/\//i.test(s) ? s : `https://${s}`)
    const local = u.hostname === 'localhost'
    if ((u.protocol !== 'https:' && !(local && u.protocol === 'http:')) || (!local && !u.hostname.includes('.')) || u.username) return null
    return u.origin
  } catch {
    return null
  }
}
export function widgetErrors(f: WidgetForm): { name?: 'required' | 'tooLong'; sites?: ('invalid' | null)[]; none?: boolean } {
  const name = f.name.trim()
  const sites = f.sites.map((s) => (s.trim() && !siteOrigin(s) ? 'invalid' as const : null))
  return {
    ...(!name ? { name: 'required' as const } : [...name].length > WIDGET_LIMITS.name ? { name: 'tooLong' as const } : {}),
    ...(sites.some(Boolean) ? { sites } : {}),
    ...(f.sites.some((s) => s.trim()) ? {} : { none: true }),
  }
}
export const widgetBody = (f: WidgetForm) => ({
  name: f.name.trim(), allowed_origins: [...new Set(f.sites.map(siteOrigin).filter((s): s is string => !!s))], chat_link_id: f.link || null,
  greeting: { ar: f.greetingAr.trim() || null, en: f.greetingEn.trim() || null }, enabled: f.enabled,
})
