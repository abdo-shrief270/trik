/**
 * Pure logic of the consent screens (the customer panel's section and the CSV import), tested in
 * tests/unit/campaigns.spec.ts. API: tag Contacts (#76).
 */
import type { components } from '~/types/api'

export type ContactConsent = components['schemas']['ContactConsent']
export type ConsentState = components['schemas']['ConsentState']
export type ConsentEntry = components['schemas']['ConsentEntry']
export type ConsentImportReport = components['schemas']['ConsentImportReport']
export type ConsentStatus = ConsentState['status']
type Purpose = components['schemas']['ConsentPurpose']

/** The state recorded for a purpose (`none` when nothing is). */
export function consentFor(consent: Pick<ContactConsent, 'states'> | null | undefined, purpose: Purpose): ConsentState | null {
  return consent?.states?.find((s) => s.purpose === purpose) ?? null
}
export const consentStatus = (consent: Pick<ContactConsent, 'states'> | null | undefined, purpose: Purpose): ConsentStatus => consentFor(consent, purpose)?.status ?? 'none'

/** Opted in is green, opted out red, nothing recorded neutral. */
export function consentTone(status: ConsentStatus): 'success' | 'danger' | 'neutral' {
  return status === 'granted' ? 'success' : status === 'revoked' ? 'danger' : 'neutral'
}

/** The API takes at most 1 MB of CSV or plain text. */
export const IMPORT_MAX_BYTES = 1024 * 1024
export type ImportFileProblem = 'empty' | 'too-large' | 'type'

/** Checked before the upload, so a wrong file is named at once. */
export function importFileProblem(file: { name: string; size: number } | null | undefined): ImportFileProblem | null {
  if (!file) return 'empty'
  if (!/\.(csv|txt)$/i.test(file.name)) return 'type'
  if (file.size <= 0) return 'empty'
  if (file.size > IMPORT_MAX_BYTES) return 'too-large'
  return null
}

/** The report's numbers in reading order, with the tone of each tile. */
export const REPORT_ROWS = [
  { id: 'granted', tone: 'success' },
  { id: 'already_granted', tone: 'default' },
  { id: 'opted_out', tone: 'warning' },
  { id: 'duplicates', tone: 'default' },
  { id: 'rejected', tone: 'danger' },
] as const satisfies readonly { id: keyof ConsentImportReport; tone: 'default' | 'success' | 'warning' | 'danger' }[]

/** What the import's toast says: something new was granted, nothing changed, or nothing in the file was usable. */
export function importOutcome(r: Pick<ConsentImportReport, 'accepted' | 'granted'>): 'granted' | 'unchanged' | 'nothing' {
  if (r.granted > 0) return 'granted'
  return r.accepted > 0 ? 'unchanged' : 'nothing'
}
