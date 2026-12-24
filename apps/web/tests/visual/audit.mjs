// The checks every screenshot is held to. `audit` runs inside the page (Playwright serialises it), so it must not
// use anything from this module's scope.

/**
 * Runs in the browser: is there a page to judge yet? Vue has mounted the app on `#__nuxt`, it has set the language,
 * and there is something to read. On a busy machine that comes well after the `load` event, and an empty document
 * passes every check below. A prerendered page (the landing) has its text before that: it must still come alive.
 */
export function mounted() {
  return !!document.querySelector('#__nuxt')?.__vue_app__ && document.documentElement.lang !== '' && document.body.innerText.trim() !== ''
}

/**
 * Runs in the browser: what Nuxt says went wrong, when it swapped the page for its error page (its own 404 / 500, or
 * the app's error.vue, whatever that looks like); otherwise ''. The error page passes every layout check.
 */
export function crash() {
  const error = document.querySelector('#__nuxt')?.__vue_app__?.$nuxt?.payload?.error
  if (error) return `${error.statusCode ?? 500} ${error.message ?? ''}`.trim().slice(0, 160)
  return /^\s*(404|500)\s*$/.test(document.querySelector('h1')?.textContent ?? '') ? document.body.innerText.replace(/\s+/g, ' ').slice(0, 160) : ''
}

/** Runs in the browser. Returns what the page looks like to a phone, a keyboard and a screen reader. */
export function audit() {
  const de = document.documentElement
  // clientWidth, not innerWidth: innerWidth includes a classic scrollbar, which would hide a 15 px overflow.
  const vw = de.clientWidth
  const style = (el) => getComputedStyle(el)
  const visible = (el) => {
    const r = el.getBoundingClientRect()
    return r.width > 0 && r.height > 0 && el.checkVisibility({ visibilityProperty: true })
  }
  const text = (el) => (el?.textContent ?? '').replace(/\s+/g, ' ').trim()
  const byIds = (ids) => (ids ?? '').split(/\s+/).filter(Boolean).map((id) => text(document.getElementById(id))).join(' ').trim()
  const describe = (el) => `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''}.${String(el.getAttribute('class') ?? '').split(/\s+/).slice(0, 4).join('.')}`

  // 1. Horizontal overflow: the page scrolls sideways…
  const overflowX = Math.max(de.scrollWidth, document.body.scrollWidth) - vw
  // …or it does not scroll but content is cut off at the edge (the landing clips its overflow so decorative glows
  // cannot widen the page; real content pushed past the edge is then silently lost). Elements inside their own
  // scroller or clipping box, and decoration (aria-hidden, pointer-events: none), are left out.
  const managed = (el) => {
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      if (['auto', 'scroll', 'hidden', 'clip'].includes(style(p).overflowX)) return true
    }
    return false
  }
  const past = (el) => {
    const r = el.getBoundingClientRect()
    return r.width > 1 && (r.right > vw + 1 || r.left < -1)
  }
  const offenders = [...document.querySelectorAll('body *')].filter(
    (el) => past(el) && visible(el) && !el.closest('[aria-hidden="true"]') && style(el).pointerEvents !== 'none' && !managed(el),
  )
  // …or a table scrolls inside its own box: fine for a wide report, not for the pages that must fit (FITS)
  const tableOverflow = Math.max(0, ...[...document.querySelectorAll('main table')].map((t) => t.parentElement.scrollWidth - t.parentElement.clientWidth))
  const clipped = offenders.filter((el) => !offenders.includes(el.parentElement)).map(describe)

  // 2. Controls without an accessible name.
  const name = (el) =>
    el.getAttribute('aria-label')?.trim() || byIds(el.getAttribute('aria-labelledby')) || text(el) || el.getAttribute('title')?.trim() ||
    [...el.querySelectorAll('img[alt], svg[aria-label]')].map((i) => i.getAttribute('alt') || i.getAttribute('aria-label')).join(' ').trim() ||
    (el.matches('input') ? el.value : '')
  const controls = [...document.querySelectorAll('a[href], button, summary, input[type=submit], input[type=button], [role=button], [role=link], [role=tab], [role=menuitem], [role=switch]')].filter(visible)
  const unnamed = controls.filter((el) => !name(el)).map(describe)

  // 3. Form fields without a label (a placeholder is not a label).
  const labelled = (el) =>
    el.getAttribute('aria-label')?.trim() || byIds(el.getAttribute('aria-labelledby')) || (el.id && text(document.querySelector(`label[for="${CSS.escape(el.id)}"]`))) ||
    text(el.closest('label')) || el.getAttribute('title')?.trim()
  const fields = [...document.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]), select, textarea, [role=combobox], [role=textbox], [role=slider], [role=spinbutton]')].filter(visible)
  const unlabelled = fields.filter((el) => !labelled(el)).map(describe)

  const active = document.activeElement
  return {
    blank: document.body.innerText.trim() === '',
    overflowX,
    clipped,
    tableOverflow,
    unnamed,
    unlabelled,
    // not failures: for reading the report
    h1: document.querySelectorAll('h1').length,
    smallTargets: controls.filter((el) => { const r = el.getBoundingClientRect(); return r.width < 32 || r.height < 32 }).length,
    focus: active && active !== document.body ? { el: describe(active), invalid: active.getAttribute('aria-invalid') === 'true' } : null,
    alerts: [...document.querySelectorAll('[role=alert]')].filter(visible).length,
    dir: de.dir,
    lang: de.lang,
    title: document.title,
  }
}

/** What fails the run, as a list of sentences (empty: the page passes). */
export function failures(result) {
  if (result.failed) return [`did not load: ${result.failed}`]
  // nothing to scroll, nothing to cut, no control without a name: an empty page would pass everything
  if (result.blank) return ['did not load: the page is empty']
  const out = []
  if (result.overflowX > 0) out.push(`scrolls sideways by ${result.overflowX} px`)
  else if (result.clipped.length) out.push(`content cut off at the edge: ${result.clipped.slice(0, 3).join(', ')}`)
  if (result.fits && result.tableOverflow > 0) out.push(`a table scrolls sideways by ${result.tableOverflow} px`)
  for (const o of (result.overlays ?? []).slice(0, 6)) out.push(o)
  if (result.unnamed.length) out.push(`${result.unnamed.length} control(s) without a name: ${result.unnamed.slice(0, 3).join(', ')}`)
  if (result.unlabelled.length) out.push(`${result.unlabelled.length} field(s) without a label: ${result.unlabelled.slice(0, 3).join(', ')}`)
  if (result.expectFocusInvalid && !result.focus?.invalid) out.push('after a failed submit the keyboard is not on the first invalid field')
  if (result.expectFocusInvalid && result.alerts !== 1) out.push(`a failed submit should raise exactly one alert, found ${result.alerts}`)
  return out
}
