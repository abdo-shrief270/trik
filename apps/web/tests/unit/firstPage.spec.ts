import { readFileSync } from 'node:fs'
import { expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

/** The words of the page before the app (app/spa-loading-template.html) can't come from the locale files: they must say the same. */
it('the fallback of the first page says what the app says', () => {
  const html = readFileSync(new URL('../../app/spa-loading-template.html', import.meta.url), 'utf8')
  for (const words of [ar, en]) {
    expect(html).toContain(words.errors.network)
    expect(html).toContain(words.ui.error.retry)
  }
  // nothing from elsewhere: whatever it loaded could be missing as well
  expect(html).not.toMatch(/\b(src|href)=|url\(|import\(|fetch\(/)
})
