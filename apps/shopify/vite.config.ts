import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// Shopify's components (s-*) and App Bridge's (ui-*) are custom elements from Shopify's CDN, never Vue components.
const isCustomElement = (tag: string) => tag.startsWith('s-') || tag.startsWith('ui-')

export default defineConfig({
  plugins: [vue({ template: { compilerOptions: { isCustomElement } } })],
  build: {
    outDir: 'dist',
    // The document is the API's (Modules\Commerce\Http\ShopifyPage: it says who may frame it), so the names are fixed:
    // /assets/app.js and /assets/app.css, revalidated at each opening (infra/edge/Caddyfile).
    rollupOptions: {
      input: 'src/main.ts',
      output: { entryFileNames: 'assets/app.js', assetFileNames: 'assets/app[extname]', codeSplitting: false },
    },
    modulePreload: false,
  },
  test: {
    projects: [
      { extends: true, test: { name: 'pages', environment: 'happy-dom', include: ['tests/unit/**/*.spec.ts'] } },
      {
        // Shopify's own tester reads each shopify.extension.toml and stands in for its host
        oxc: { jsx: { runtime: 'automatic', importSource: 'preact' } },
        test: { name: 'extensions', environment: 'happy-dom', server: { deps: { inline: [/ui-extensions-tester/] } }, include: ['extensions/*/tests/**/*.test.tsx'] },
      },
    ],
  },
})
