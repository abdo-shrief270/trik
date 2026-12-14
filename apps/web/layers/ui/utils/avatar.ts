/** Avatar helpers used by UiAvatar. In the layer itself, so any app extending it (web, admin) has them. */

/** Initials for an avatar: first letters of the first two words (works for Arabic too). */
export function initials(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean)
  return (words.slice(0, 2).map((w) => [...w][0]).join('') || '?').toUpperCase()
}

/** A stable tint per id, so the same person or workspace always gets the same colour. */
const TINTS = ['bg-indigo-soft text-indigo-strong', 'bg-clay-bg text-clay', 'bg-success-bg text-success', 'bg-warning-bg text-warning', 'bg-haze-bg text-haze']
export function tint(id: string): string {
  let h = 0
  for (const ch of id) h = (h * 31 + ch.charCodeAt(0)) >>> 0
  return TINTS[h % TINTS.length]!
}
