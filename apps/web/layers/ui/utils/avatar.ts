/** Avatar helpers used by UiAvatar. In the layer itself, so any app extending it (web, admin) has them. */

/**
 * Initials for an avatar: the first letter or digit of the first `max` words, skipping punctuation and emoji, so
 * "Nadine (you)" is "NY" and never "N(". Works for Arabic too; a lone ه is written هـ, as people write it.
 */
export function initials(name: string, max = 2): string {
  const letters = name.normalize('NFC').split(/\s+/).map((w) => w.match(/[\p{L}\p{N}]/u)?.[0]).filter((l): l is string => !!l).slice(0, max)
  if (letters.length === 1 && letters[0] === 'ه') return 'هـ'
  return letters.join('').toUpperCase() || '?'
}

/** A stable tint per id, so the same person or workspace always gets the same colour. */
const TINTS = ['bg-indigo-soft text-indigo-strong', 'bg-clay-bg text-clay', 'bg-success-bg text-success', 'bg-warning-bg text-warning', 'bg-haze-bg text-haze']
export function tint(id: string): string {
  let h = 0
  for (const ch of id) h = (h * 31 + ch.charCodeAt(0)) >>> 0
  return TINTS[h % TINTS.length]!
}
