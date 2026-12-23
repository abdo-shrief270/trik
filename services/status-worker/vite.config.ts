import vue from '@vitejs/plugin-vue'
import type { Plugin } from 'vite'
import { defineConfig } from 'vitest/config'
import { deviceTheme } from './src/build/deviceTheme.ts'

/** The tokens' dark theme follows the device here (see src/build/deviceTheme.ts). */
function tokensFollowDevice(): Plugin {
  return {
    name: 'trik-status:device-theme',
    enforce: 'pre',
    transform(code, id) {
      return id.split('?')[0]!.replaceAll('\\', '/').endsWith('/design-tokens/tokens.css') ? { code: deviceTheme(code), map: null } : null
    },
  }
}

/**
 * Both fonts are needed on every page (Geist for Latin and digits, Cairo for Arabic), so the page asks for them at
 * once instead of after the CSS is read: less time on the fallback font. They are the Worker's own files.
 */
function preloadFonts(): Plugin {
  return {
    name: 'trik-status:preload-fonts',
    transformIndexHtml: {
      order: 'post',
      handler(_html, ctx) {
        return Object.keys(ctx.bundle ?? {}).filter((file) => file.endsWith('.woff2')).sort().map((file) => ({
          tag: 'link', attrs: { rel: 'preload', as: 'font', type: 'font/woff2', href: `/${file}`, crossorigin: '' }, injectTo: 'head' as const,
        }))
      },
    },
  }
}

// The SPA builds into dist/, which the Worker serves as static assets. No source maps: nothing internal ships.
export default defineConfig({
  plugins: [tokensFollowDevice(), vue(), preloadFonts()],
  build: { outDir: 'dist', emptyOutDir: true, sourcemap: false, target: 'es2022', assetsInlineLimit: 0 },
  test: { include: ['tests/**/*.test.ts'], environment: 'node' },
})
