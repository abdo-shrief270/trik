/**
 * The sound of a notification (S1: "Sound, while Trik is open"). The API says for each notification whether this person
 * chose a sound for its kind (`sound`). Browsers allow sound only after the person has pressed something on the page, and
 * several tabs of Trik hear the same news: one of them plays it. The layout calls this once.
 */
const SOUND = '/sounds/notification.wav'
/** A burst of news is one sound. */
const QUIET_MS = 3000
const PLAYED_KEY = 'trik.notificationSound'

export function useNotificationSound() {
  let audio: HTMLAudioElement | null = null
  onRealtime((e) => {
    if (e.type !== 'notification.created' || e.sound !== true || !navigator.userActivation?.hasBeenActive) return
    try {
      const last = JSON.parse(localStorage.getItem(PLAYED_KEY) ?? 'null') as { id?: string; at?: number } | null
      if (last && (last.id === e.id || Date.now() - (last.at ?? 0) < QUIET_MS)) return
      localStorage.setItem(PLAYED_KEY, JSON.stringify({ id: e.id, at: Date.now() }))
    } catch {
      // no storage here: every tab plays, which is better than none
    }
    audio ??= new Audio(SOUND)
    audio.currentTime = 0
    void audio.play().catch(() => {}) // refused by the browser or the device: the bell still counts
  })
}
