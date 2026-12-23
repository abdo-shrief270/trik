/** A courier's name from its key in the API ("bosta" → "Bosta"). Names are written the same in both languages. */
const NAMES: Record<string, string> = { jt: 'J&T', 'j&t': 'J&T', dhl: 'DHL', smsa: 'SMSA' }
export const courierName = (key: string): string => NAMES[key.toLowerCase()] ?? key.split(/[_-]+/).filter(Boolean).map((w) => w[0]!.toUpperCase() + w.slice(1)).join(' ')
