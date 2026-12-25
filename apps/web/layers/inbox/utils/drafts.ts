import type { Message } from '../composables/useInbox'
import type { MediaFile } from './attachments'

/** What people typed in each chat and did not send, by person and conversation: for as long as the tab is open, in memory only. */
export const replyDrafts = new Map<string, { text: string; note: string; file?: MediaFile | null }>()

/** What people typed under each comment and did not send, by person, comment and kind of answer. In memory only. */
export const commentDrafts = new Map<string, string>()

/**
 * Messages on their way, or refused, by person and conversation (newest first), in memory only. They stay with their
 * own chat when another one is opened, with the same Idempotency-Key: coming back shows "Not sent" with "Try again"
 * instead of nothing, and trying again can never send a message twice.
 */
const unsent = new Map<string, Message[]>()
export const unsentOf = (key: string): Message[] => unsent.get(key) ?? []
export function keepUnsent(key: string, message: Message): void {
  unsent.set(key, [message, ...unsentOf(key).filter((m) => m.id !== message.id)])
}
export function dropUnsent(key: string, id: string | undefined): void {
  const rest = unsentOf(key).filter((m) => m.id !== id)
  if (rest.length) unsent.set(key, rest)
  else unsent.delete(key)
}

/** The last message on its way, by person and conversation. */
const lines = new Map<string, Promise<unknown>>()

/**
 * Sends one after the other: a long text goes in parts, and two quick replies must not overtake each other on the way.
 * When one is refused, those written after it are not sent either (they fail with it, each with "Try again").
 */
export function inTurn<T>(key: string, send: () => Promise<T>): Promise<T> {
  const before = lines.get(key)
  const mine = before ? before.then(send) : send()
  lines.set(key, mine)
  const done = () => void (lines.get(key) === mine && lines.delete(key))
  mine.then(done, done)
  return mine
}

/** The answer of a send put in place of its "sending" bubble; a refresh may have brought the same message first. */
export function settleSent(messages: Message[], localId: string, sent: Message | undefined): Message[] {
  if (!sent) return messages
  if (messages.some((m) => m.id === sent.id)) return messages.filter((m) => m.id !== localId)
  return messages.map((m) => (m.id === localId ? sent : m))
}

/** Text given back to a box that is not empty: before what was typed since, never over it. */
export const giveBack = (refused: string, typed: string): string => (!typed.trim() ? refused : !refused.trim() || typed === refused ? typed : `${refused}\n${typed}`)
