import { defineConfig } from 'vitest/config'
import { defineVitestProject } from '@nuxt/test-utils/config'

// The logic under test (app/utils, layers/*/utils) is plain TypeScript: node, no Nuxt. A component test
// (`tests/nuxt/**/*.spec.ts`) runs in the Nuxt environment (auto-imports, SFC compile).
export default defineConfig({
  test: {
    projects: [
      { test: { name: 'unit', environment: 'node', include: ['tests/unit/**/*.spec.ts'] } },
      await defineVitestProject({ test: { name: 'nuxt', environment: 'nuxt', testTimeout: 30_000, hookTimeout: 30_000, include: ['tests/nuxt/**/*.spec.ts'] } }),
    ],
  },
})
