import type { WaNumber } from './whatsappSetup'

/**
 * A number on the seller's own Meta app (Settings › WhatsApp, feature `own_meta_app`), the logic kept out of the
 * component so it can be tested: which details the form asks for, how each is checked before it is sent, and which field
 * each of the API's refusals is about.
 */
export const OWN_APP_FIELDS = ['app_id', 'app_secret', 'external_id', 'waba_id', 'access_token', 'pin'] as const
export type OwnAppField = (typeof OWN_APP_FIELDS)[number]
export type OwnAppForm = Record<OwnAppField, string>

export const emptyOwnApp = (): OwnAppForm => ({ app_id: '', app_secret: '', external_id: '', waba_id: '', access_token: '', pin: '' })

const FORMAT: Record<OwnAppField, RegExp> = {
  app_id: /^\d{5,25}$/,
  app_secret: /^[A-Za-z0-9]{16,128}$/,
  external_id: /^\d{5,25}$/,
  waba_id: /^\d{5,25}$/,
  access_token: /^[A-Za-z0-9._|~+/=-]{16,2048}$/,
  pin: /^\d{6}$/,
}

/** What the form is for: a new number, details missing on a connected one, a change, or a move from Trik's app or 360dialog. */
export type OwnAppMode = 'new' | 'add' | 'change' | 'move'
export function ownAppMode(number: Pick<WaNumber, 'own_app' | 'needs_own_app'> | null): OwnAppMode {
  return !number ? 'new' : number.own_app ? 'change' : number.needs_own_app ? 'add' : 'move'
}

/**
 * The fields shown. The PIN only once Meta said the number is not registered; the account id of a number already on Meta only
 * once Meta said it is the wrong one (it was typed by hand, and never checked before).
 */
export function ownAppFields(mode: OwnAppMode, provider: string | undefined, pin: boolean, account = false): OwnAppField[] {
  const ids: OwnAppField[] = mode === 'new' || (mode === 'move' && provider !== 'meta_cloud') ? ['external_id', 'waba_id'] : account ? ['waba_id'] : []
  return ['app_id', 'app_secret', ...ids, 'access_token', ...(pin ? (['pin'] as const) : [])]
}

/** Empty is fine where Trik already has the value: a change, or the token of a number that already sends. */
export function ownAppOptional(mode: OwnAppMode, field: OwnAppField): boolean {
  return mode === 'change' || (mode === 'add' && field === 'access_token')
}

/** Digits typed on an Arabic keyboard, and the spaces a copy brings along. */
export function cleanOwnApp(form: OwnAppForm, western: (s: string) => string): OwnAppForm {
  const clean = emptyOwnApp()
  for (const f of OWN_APP_FIELDS) {
    const v = form[f].replace(/\s+/g, '')
    clean[f] = f === 'app_secret' || f === 'access_token' ? v : western(v)
  }
  return clean
}

export function checkOwnApp(form: OwnAppForm, fields: readonly OwnAppField[], mode: OwnAppMode): Partial<Record<OwnAppField, 'required' | 'format'>> {
  const errors: Partial<Record<OwnAppField, 'required' | 'format'>> = {}
  for (const f of fields) {
    if (!form[f]) {
      if (!ownAppOptional(mode, f)) errors[f] = 'required'
    } else if (!FORMAT[f].test(form[f])) errors[f] = 'format'
  }
  return errors
}

/** Every refusal of the API with words of its own (`whatsapp.ownApp.errors.<code>`), and the field it is about. */
export const OWN_APP_ERRORS: Record<string, OwnAppField | null> = {
  'own-app-secret-wrong': 'app_secret',
  'own-app-token-invalid': 'access_token',
  'own-app-token-other-app': 'access_token',
  'own-app-token-temporary': 'access_token',
  'own-app-token-permissions': 'access_token',
  'own-app-account-not-found': 'waba_id',
  'own-app-number-not-in-account': 'external_id',
  'own-app-number-not-registered': 'pin',
  'own-app-pin-wrong': 'pin',
  'own-app-pin-wait': 'pin',
  'own-app-number-not-verified': null,
  'own-app-register-failed': null,
  'own-app-number-refused': 'access_token',
  'own-app-number-other-phone': 'external_id',
  'own-app-meta-unavailable': null,
  'own-app-account-elsewhere': null,
  'number-already-connected': 'external_id',
  'number-connected-elsewhere': null,
  'number-connect-in-progress': null,
}
/** Refusals after which the form asks for the PIN. */
export const needsPin = (code: string) => code === 'own-app-number-not-registered' || code === 'own-app-pin-wrong' || code === 'own-app-pin-wait'

/** Refusals after which the form asks for the account id, when it didn't: the one Trik has is wrong, or the token can't open it. */
export const needsAccount = (code: string) => code === 'own-app-account-not-found' || code === 'own-app-number-not-in-account'

/** Days until the access token ends, when it has an end (0: today or already). */
export function tokenDaysLeft(expiresAt: string | null | undefined, now: number = Date.now()): number | null {
  const at = expiresAt ? Date.parse(expiresAt) : NaN
  return Number.isNaN(at) ? null : Math.max(0, Math.floor((at - now) / 86_400_000))
}

/** Can this number be put on the seller's own app? Real, connected, and on Meta or 360dialog. */
export const canUseOwnApp = (n: Pick<WaNumber, 'status' | 'test' | 'provider'>) => n.status === 'active' && !n.test && (n.provider === 'meta_cloud' || n.provider === '360dialog')
