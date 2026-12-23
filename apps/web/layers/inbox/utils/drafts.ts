/** What people typed in each chat and did not send, by person and conversation: for as long as the tab is open, in memory only. */
export const replyDrafts = new Map<string, { text: string; note: string }>()
