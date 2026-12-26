/** Links to the marketing site with a name in them, so that its visits and WhatsApp presses are counted per reel or post (#177). */

/**
 * The name as the site reads it from the address: small Latin letters and digits, starting with a letter ("Reel 1" is
 * `reel-1`). The same rule as `sourceName` of apps/landing/app/utils/visits.ts; packages/contracts/site-source-names.json
 * holds both, and the API, to it.
 */
export function reelName(typed: string): string | null {
  if (typed.length > 200 || typed.includes('@')) return null
  const name = toWesternDigits(typed).toLowerCase().replace(/[^a-z0-9_]+/g, '-').replace(/^[-_]+|[-_]+$/g, '')
  return name.length <= 40 && /^[a-z]/.test(name) && !/\d{9}/.test(name) ? name : null
}

/** The site is Arabic at `/` and English at `/en`. */
export const reelLink = (site: string, name: string, language: string) => `${site.replace(/\/+$/, '')}/${language === 'en' ? 'en' : ''}?r=${name}`

/** Presses as a share of the visits; null while there is no visit to divide by. */
export const pressRate = (r: { visits: number; whatsapp: number }) => (r.visits ? r.whatsapp / r.visits : null)
