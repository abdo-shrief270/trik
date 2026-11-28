/**
 * Where to go after signing in (?next=…). Only paths inside this app: anything else (another site, a
 * protocol-relative //evil.example, a backslash trick) falls back to home, so the link can't be used to send
 * people elsewhere after they sign in.
 */
export function safeNext(next: unknown, fallback = '/'): string {
  if (typeof next !== 'string' || next.length > 2000) return fallback
  if (!next.startsWith('/') || next.startsWith('//') || next.includes('\\') || /\p{Cc}/u.test(next)) return fallback
  if (/^\/(sign-in|sign-up|forgot-password|reset-password)(\/|\?|$)/.test(next)) return fallback
  return next
}
