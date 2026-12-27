/** The pictures a shared link shows: one per page and language in public/og, drawn by `pnpm og` (scripts/og.mjs). */
export const OG_IMAGES = ['home', 'features', 'confirmation', 'risk', 'inbox', 'stores', 'how', 'pricing', 'help'] as const
export type OgImage = (typeof OG_IMAGES)[number]
export const OG_WIDTH = 1200
export const OG_HEIGHT = 630

export function isOgImage(v: string): v is OgImage {
  return (OG_IMAGES as readonly string[]).includes(v)
}
export function ogImagePath(image: OgImage, locale: string): string {
  return `/og/${image}-${locale === 'en' ? 'en' : 'ar'}.png`
}
