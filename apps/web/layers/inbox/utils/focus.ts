/**
 * Focus that follows the view (a phone's next screen, the panel beside the chat) without drawing a ring for someone
 * who is not using the keyboard. The ring comes back with the next key, and always for a keyboard user.
 */
let keys = false
if (typeof window !== 'undefined') {
  window.addEventListener('keydown', () => (keys = true), true)
  window.addEventListener('pointerdown', () => (keys = false), true)
}

export function quietFocus(el: HTMLElement | null | undefined, usingKeys = keys): void {
  if (!el) return
  if (!usingKeys) {
    el.style.outline = 'none'
    const back = () => {
      el.style.outline = ''
      el.removeEventListener('blur', back)
      window.removeEventListener('keydown', back, true)
    }
    el.addEventListener('blur', back)
    window.addEventListener('keydown', back, true)
  }
  el.focus({ preventScroll: true })
}
