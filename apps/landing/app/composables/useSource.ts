/** The link this visit came through ("reel1"), or null: set by plugins/visits.client.ts, in memory only. */
export const useSource = () => useState<string | null>('source', () => null)
