import { defineConfig } from '@playwright/test'

/**
 * The browser tests (tests/e2e). By default against `pnpm dev`; with E2E_BUILD=1 against the last `pnpm generate`, as CI does: nothing is
 * compiled while a test waits, so the times are the app's own. No retries: a test that needs a second try is broken.
 */
const built = !!process.env.E2E_BUILD
const port = Number(process.env.PORT ?? 3000)

export default defineConfig({
  testDir: 'tests/e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: 0,
  workers: process.env.CI ? 4 : 2,
  timeout: 45_000,
  expect: { timeout: 10_000 },
  reporter: process.env.CI ? [['github'], ['list']] : 'list',
  use: { baseURL: `http://localhost:${port}`, trace: 'retain-on-failure' },
  webServer: {
    command: built ? 'node tests/e2e/serve.mjs' : 'pnpm dev',
    url: `http://localhost:${port}`,
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
})
