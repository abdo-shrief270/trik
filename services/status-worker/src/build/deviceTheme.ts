/**
 * The shared tokens (`packages/design-tokens/tokens.css`) keep their dark values under `[data-theme="dark"]`: the
 * web apps set that attribute with a script before the first paint. This page runs no inline script (its CSP) and
 * has no theme switch: it follows the device. So the build rewrites that one block into
 * `@media (prefers-color-scheme: dark) { :root { … } }`: the same values, no copy to keep in step, no flash, and
 * dark works without JavaScript. `color-scheme` comes along with the tokens.
 */
const DARK_BLOCK = /@media not print\s*\{\s*\[data-theme="dark"\]\s*\{/

export function deviceTheme(css: string): string {
  if (!DARK_BLOCK.test(css)) throw new Error('tokens.css: the dark theme block was not found (did its format change?)')
  return css.replace(DARK_BLOCK, '@media screen and (prefers-color-scheme: dark) {\n:root {')
}
