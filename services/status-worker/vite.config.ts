import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// The SPA builds into dist/, which the Worker serves as static assets. No source maps: nothing internal ships.
export default defineConfig({
  plugins: [vue()],
  build: { outDir: 'dist', emptyOutDir: true, sourcemap: false, target: 'es2022', assetsInlineLimit: 0 },
  test: { include: ['tests/**/*.test.ts'], environment: 'node' },
})
