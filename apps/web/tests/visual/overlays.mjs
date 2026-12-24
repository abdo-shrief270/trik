// Is anything that floats (a menu, a help bubble, a tooltip, a list of choices) covered by something else, cut off, or
// outside the window? `covered` runs inside the page (Playwright serialises it): nothing from this module's scope.

/** Runs in the browser: the open floating pieces that a person can't see or press in full, with why. */
export function covered() {
  const out = []
  const vw = document.documentElement.clientWidth
  const vh = window.innerHeight
  const name = (el) => `${el.getAttribute('role') ?? el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 50)}"`
  for (const el of document.querySelectorAll('[role=menu], [role=tooltip], [role=dialog]:not(dialog), .z-menu')) {
    if (el.parentElement?.closest('[role=menu], [role=dialog]:not(dialog), .z-menu')) continue // a list inside one: judged with it
    const r = el.getBoundingClientRect()
    if (!el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) || r.width < 8 || r.height < 8) continue
    if (r.left < -1 || r.right > vw + 1 || r.top < -1 || r.bottom > vh + 1) out.push(`${name(el)} is outside the window (${[r.left, r.top, vw - r.right, vh - r.bottom].map(Math.round).join(', ')})`)
    const was = el.style.pointerEvents
    el.style.pointerEvents = 'auto' // a tooltip lets the pointer through: elementFromPoint would look past it
    const over = new Map()
    let seen = 0
    let points = 0
    for (let i = 0; i < 6; i++) for (let j = 0; j < 6; j++) {
      const x = r.left + 6 + ((r.width - 12) * i) / 5
      const y = r.top + 6 + ((r.height - 12) * j) / 5
      if (x < 0 || y < 0 || x >= vw || y >= vh) continue
      points++
      const hit = document.elementFromPoint(x, y)
      if (hit && (el.contains(hit) || hit.contains(el) && hit === el)) { seen++; continue }
      if (hit?.closest('.z-toast')) { seen++; continue } // a toast lies on top on purpose, for a few seconds
      const by = hit?.closest('aside, nav, header, dialog, table, section, main') ?? hit
      if (by) over.set(by, (over.get(by) ?? 0) + 1)
    }
    el.style.pointerEvents = was
    if (points && seen < points) {
      const [by, n] = [...over].sort((a, b) => b[1] - a[1])[0] ?? []
      out.push(`${name(el)} is covered at ${points - seen} of ${points} points${by ? ` by <${by.tagName.toLowerCase()}> ${by.dataset?.test ?? by.getAttribute('aria-label') ?? ''} (${n})` : ' (cut off)'}`)
    }
  }
  return out
}

/** Marks what opens something, once per kind and place: the first and the last of many alike (a table's row menus). What is in an open sheet or drawer comes first. */
function triggers() {
  const kinds = new Map()
  const seen = (el) => el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && el.getBoundingClientRect().width > 0
  const add = (el, kind) => { const k = `${kind}|${el.closest('tr, li[data-row-key], [data-row-key]') ? 'row' : ''}|${(el.getAttribute('aria-label') ?? el.innerText ?? '').replace(/[\d#]+/g, '').trim().slice(0, 40)}`; (kinds.get(k) ?? kinds.set(k, []).get(k)).push(el) }
  for (const el of document.querySelectorAll('[aria-haspopup=menu], [aria-haspopup=listbox], [aria-haspopup=dialog][aria-expanded], button[aria-expanded=false]')) if (seen(el) && !el.disabled) add(el, 'press')
  for (const tip of document.querySelectorAll('[role=tooltip]')) if (tip.parentElement && seen(tip.parentElement)) add(tip.parentElement, 'hover')
  let n = 0
  const list = []
  for (const [k, els] of kinds) for (const el of new Set([els[0], els.at(-1)])) { el.dataset.sweep = String(n); list.push({ id: n++, how: k.split('|')[0], label: k.split('|')[2], inside: !!el.closest('dialog[open]') }) }
  return list.sort((a, b) => b.inside - a.inside)
}

/** Closes what a press opened: Esc for a menu or a bubble, and every sheet or drawer but the ones the picture was taken with. */
async function closeAll(page, keep) {
  if (await page.evaluate(() => [...document.querySelectorAll('[role=menu], [role=tooltip], [role=dialog]:not(dialog), .z-menu')].some((e) => e.checkVisibility() && !e.querySelector('dialog')))) await page.keyboard.press('Escape')
  await page.waitForTimeout(200)
  await page.evaluate((keep) => { for (const d of document.querySelectorAll('dialog[open]')) if (!keep || !('sweepKeep' in d.dataset)) d.close() }, keep)
}

/** Opens everything on the page that opens, one at a time: what was covered, and what could not be tried (its name). */
export async function sweep(page) {
  const found = new Set()
  const missed = []
  const here = () => new URL(page.url()).pathname
  const start = here()
  const list = await page.evaluate(triggers)
  await page.evaluate(() => { for (const d of document.querySelectorAll('dialog[open]')) d.dataset.sweepKeep = '' })
  let inside = true
  for (const [i, t] of list.entries()) {
    if (inside && !t.inside) { inside = false; await closeAll(page, false) }
    const el = page.locator(`[data-sweep="${t.id}"]`)
    try {
      // in view first, and still: a menu may close when the page scrolls under it
      await el.scrollIntoViewIfNeeded({ timeout: 1500 })
      await page.waitForTimeout(50)
      if (t.how === 'hover') await el.hover({ timeout: 1500 })
      else await el.click({ timeout: 1500 })
      await page.waitForTimeout(t.how === 'hover' ? 700 : 350)
      for (const f of await page.evaluate(covered)) found.add(`${t.how} "${t.label}": ${f}`)
    } catch { missed.push(`${t.how} "${t.label}"`) } // gone since (what came before it changed the page), or something lies over it
    if (here() !== start) { missed.push(...list.slice(i + 1).map((x) => `${x.how} "${x.label}"`)); break }
    if (t.how === 'hover') await page.mouse.move(0, 0)
    else await closeAll(page, inside)
  }
  return { found: [...found], tried: list.length - missed.length, missed }
}
