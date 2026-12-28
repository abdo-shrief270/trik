import { defineConfig } from '@playwright/test'

/**
 * The journey (docs/frontend/browser-tests.md): one seller, from sign-up to a delivered order, on a copy of Trik that stack.sh started. The steps
 * are tests in one file, one after the other, in one browser: the first that fails says what broke, and those after it are not run.
 */
export default defineConfig({
  testDir: '.',
  outputDir: '../../test-results/journey',
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  captureGitInfo: { commit: false, diff: false }, // it would ask GitHub, and nothing here asks anybody
  timeout: 60_000,
  // what comes by itself passes through a queue, a worker and the live connection
  expect: { timeout: 20_000 },
  reporter: [...(process.env.CI ? [['github'] as const] : []), ['./steps.ts']],
  use: {
    baseURL: `http://localhost:${process.env.APP_PORT}`,
    // eslint-disable-next-line no-restricted-syntax -- the seller's own device, not how the app writes numbers
    locale: 'ar-EG',
    timezoneId: 'Africa/Cairo',
    viewport: { width: 1440, height: 900 },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    actionTimeout: 15_000,
  },
})
