import type { components } from '~/types/api'
import type { ContactFlag, ContactProfile } from '../../contacts/utils/customers'

/**
 * Pure logic of the block and flag dialogs (W62): the reason's rules, which orders a block leaves open, which flags
 * are already on the customer. Tested in tests/unit/customerSafety.spec.ts.
 */
type Order = components['schemas']['Order']

/** What the dialogs need of a customer: the profile has it all, and so does the chat's customer block. */
export interface SafetyContact {
  id: string
  name: string | null
  /** As the API sent it: masked for a role without `contacts.pii.view`, and shown as it came. */
  phone?: string | null
  blocked?: ContactProfile['blocked'] | boolean | null
  flags?: readonly ContactFlag[] | null
}

export const REASON_MAX = 500
export const BLOCK_PERMISSION = 'contacts.contacts.block'
export const FLAG_PERMISSION = 'contacts.contacts.update'

/** The reason as it is sent: trimmed; an empty block reason is null (optional), a flag always has one. */
export const cleanReason = (reason: string): string => reason.trim()
/** What is wrong with a reason: a flag needs one, and both stop at 500 characters (counted as the API counts them). */
export function reasonError(mode: 'block' | 'flag', reason: string): 'required' | 'tooLong' | null {
  const text = cleanReason(reason)
  if (mode === 'flag' && !text) return 'required'
  return [...text].length > REASON_MAX ? 'tooLong' : null
}

export const isBlocked = (contact: Pick<SafetyContact, 'blocked'> | null | undefined): boolean => !!contact?.blocked
/** The team's own flag, with its reason. */
export const teamFlag = (contact: Pick<SafetyContact, 'flags'> | null | undefined): ContactFlag | null => contact?.flags?.find((f) => f.code === 'manual') ?? null
/** The flags Trik worked out from the orders: they stay whatever the team does. */
export const trikFlags = (contact: Pick<SafetyContact, 'flags'> | null | undefined): ContactFlag[] => (contact?.flags ?? []).filter((f) => f.code !== 'manual')

const CLOSED: readonly Order['status'][] = ['delivered', 'returned', 'cancelled']
/** The orders a block leaves open (it cancels nothing; their automatic reminders stop). */
export function openOrders<T extends Pick<Order, 'status'>>(orders: readonly T[] | null | undefined): T[] {
  return (orders ?? []).filter((o) => !CLOSED.includes(o.status))
}
