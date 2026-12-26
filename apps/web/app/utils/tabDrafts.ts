/**
 * What somebody typed about a customer and didn't send yet, kept in this tab (sessionStorage) under one prefix, so signing
 * out removes all of it. The order form in a chat (#112) keeps its drafts here.
 */
export const TAB_DRAFT_PREFIX = 'trik.draft.'
export type DraftStore = Pick<Storage, 'getItem' | 'setItem' | 'removeItem' | 'key' | 'length'>

/**
 * Signing out: nobody else on this device reads what was typed. `keep`: the person signed in now, whose drafts stay (a session
 * that ran out, or was closed in another tab, never came through here). Keys are `<prefix><kind>.<user>.…`.
 */
export function clearTabDrafts(store: DraftStore | null, keep?: string): void {
  try {
    if (!store) return
    const keys = Array.from({ length: store.length }, (_, i) => store.key(i)).filter((k): k is string => !!k?.startsWith(TAB_DRAFT_PREFIX))
    for (const k of keys) if (!keep || k.slice(TAB_DRAFT_PREFIX.length).split('.')[1] !== keep) store.removeItem(k)
  } catch { /* a blocked storage kept nothing */ }
}
