/**
 * Where a visit came from, and what the site says about it (#177). Nothing here stores anything on the device: the
 * link's name lives in the page's memory and is gone with it, so the site needs no consent banner. Keep it so.
 */

/** Longest name of a link, as the API takes it. */
const LONGEST = 40

/**
 * The name of a link as Trik counts it: small Latin letters and digits, starting with a letter ("Reel 1" is `reel-1`).
 * Null when nothing usable is left, or when it could be somebody's phone number or address. Trik HQ makes links with
 * the same rule (apps/admin/app/utils/reels.ts); packages/contracts/site-source-names.json holds both and the API to it.
 */
export function sourceName(raw: string | null | undefined): string | null {
  if (!raw || raw.length > 200 || raw.includes('@')) return null
  const name = raw.toLowerCase().replace(/[^a-z0-9_]+/g, '-').replace(/^[-_]+|[-_]+$/g, '')
  return name.length <= LONGEST && /^[a-z]/.test(name) && !/\d{9}/.test(name) ? name : null
}

/** The source in an address: `?r=reel1`, or utm_source and utm_campaign together ("instagram-reel1"), or the one there is. */
export function sourceIn(search: string): string | null {
  const query = new URLSearchParams(search)
  const [from, campaign] = [sourceName(query.get('utm_source')), sourceName(query.get('utm_campaign'))]
  return sourceName(query.get('r')) ?? (from && campaign ? sourceName(`${from}-${campaign}`) : null) ?? campaign ?? from
}

/** Do Not Track or Global Privacy Control: nothing is counted, and the link's name isn't used. */
export function asksForPrivacy(nav: { doNotTrack?: string | null; globalPrivacyControl?: boolean }): boolean {
  return nav.doNotTrack === '1' || nav.globalPrivacyControl === true
}

export type SiteEvent = 'visit' | 'page' | 'whatsapp'

/**
 * What loading a page is: a visit when somebody arrives from elsewhere, another page of it when they opened it from the
 * site (a new tab), and nothing when they reload it or come back to it.
 */
export function firstEvent(navigation: string | undefined, referrer: string, origin: string): SiteEvent | null {
  if (navigation === 'reload' || navigation === 'back_forward') return null
  return referrer.startsWith(`${origin}/`) ? 'page' : 'visit'
}
