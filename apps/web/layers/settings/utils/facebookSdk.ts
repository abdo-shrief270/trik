import type { FacebookSdk } from './whatsappSetup'

const SDK_URL = 'https://connect.facebook.net/en_US/sdk.js'

/**
 * Loads Meta's JavaScript SDK for Embedded Signup. Called only when the API answers a Meta launch
 * (`launch.kind = embedded_signup`): no other page or provider ever loads it. Rejects when it is blocked (an ad
 * blocker, the content security policy, offline) so the flow can say so.
 */
export function loadFacebookSdk(timeoutMs = 15_000): Promise<FacebookSdk> {
  const w = window as unknown as { FB?: FacebookSdk }
  if (w.FB) return Promise.resolve(w.FB)
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('facebook-sdk-timeout')), timeoutMs)
    const done = () => {
      clearTimeout(timer)
      if (w.FB) resolve(w.FB)
      else reject(new Error('facebook-sdk-missing'))
    }
    const script = document.createElement('script')
    script.src = SDK_URL
    script.async = true
    script.defer = true
    script.crossOrigin = 'anonymous'
    script.onload = done
    script.onerror = () => {
      clearTimeout(timer)
      reject(new Error('facebook-sdk-blocked'))
    }
    document.head.appendChild(script)
  })
}

/** Window messages (Meta's signup window reports the chosen number this way); returns how to stop listening. */
export function listenToWindowMessages(handler: (origin: string, data: unknown) => void): () => void {
  const on = (e: MessageEvent) => handler(e.origin, e.data)
  window.addEventListener('message', on)
  return () => window.removeEventListener('message', on)
}
