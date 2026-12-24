/**
 * The page's few icons, as path data (24 px grid, drawn with strokes), for the Vue page and the Worker's prerender.
 * Inline SVG: nothing loads from anywhere, so they show when Trik is down.
 */
const CIRCLE = 'M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0'

export const ICONS = {
  globe: [CIRCLE, 'M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18'],
  operational: [CIRCLE, 'M8 12.5l3 3 5-6.5'],
  degraded: ['M12 3l9 16H3z', 'M12 10v4M12 17v.5'],
  outage: [CIRCLE, 'M9 9l6 6M15 9l-6 6'],
  maintenance: ['M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.8-3.8a6 6 0 0 1-7.9 7.9l-6.9 6.9a2.1 2.1 0 0 1-3-3l6.9-6.9a6 6 0 0 1 7.9-7.9z'],
  next: ['M9 6l6 6-6 6'],
  back: ['M15 6l-6 6 6 6'],
} as const
export type IconName = keyof typeof ICONS

/** The Trik mark: the indigo square with the three ticks (the third one lime, as in the logo everywhere). */
export const MARK = {
  ticks: [
    { d: 'M3 19 L11 27 L27 9', stroke: 'rgba(255,255,255,.42)' },
    { d: 'M15 19 L23 27 L39 9', stroke: 'rgba(255,255,255,.78)' },
    { d: 'M27 19 L35 27 L51 9', stroke: '#B8F25B' },
  ],
  fill: '#4F3BF0',
  transform: 'translate(3.4 9.6) scale(0.45)',
} as const
