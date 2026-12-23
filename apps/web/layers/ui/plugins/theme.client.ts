/**
 * Starts the theme before the first render (see useTheme and public/theme.js): the page never paints in the wrong
 * theme, and the choice is followed from here on. Shared by the seller app and Trik HQ.
 */
export default defineNuxtPlugin({
  name: 'trik:theme',
  setup() {
    useTheme()
  },
})
