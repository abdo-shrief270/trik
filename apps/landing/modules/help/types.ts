/** Shapes shared by the build-time loader (this module) and the pages (apps/landing/app/pages/help). */
export type HelpLocale = 'ar' | 'en'

export interface GuideHeading {
  /** The heading's id: the explicit `<a id>` the seller app links to, or a slug of the text. */
  id: string
  text: string
  level: 2 | 3
}

export interface GuideMeta {
  slug: string
  title: string
  description: string
  order: number
  /** ISO day the guide was last checked against the UI (front matter `updated`). */
  updated: string
  headings: GuideHeading[]
  /** Slugs from the guide's "Related guides" section, in its order. */
  related: string[]
}

export interface GuideSearchEntry {
  slug: string
  title: string
  description: string
  sections: { id: string; heading: string; text: string }[]
}

export interface Guide extends GuideMeta {
  html: string
  search: GuideSearchEntry
}
