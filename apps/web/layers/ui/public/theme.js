/*
 * Sets <html data-theme> before the first paint, from the person's choice on this device (localStorage
 * "trik.theme": light, dark or device). Loaded from <head> as a file, not inline, so the Content-Security-Policy
 * needs no exception. The app's useTheme() takes over once it runs (layers/ui/composables/useTheme.ts).
 */
(function () {
  var choice = 'device'
  try { choice = localStorage.getItem('trik.theme') || 'device' } catch (e) { /* blocked storage: follow the device */ }
  var dark = choice === 'dark' || (choice !== 'light' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)
  document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light')
})()
