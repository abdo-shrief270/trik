import { writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import { defineNuxtModule } from 'nuxt/kit'
import { readPage, sitemap, type SitemapPage } from './sitemap'

/**
 * Writes sitemap.xml after `nuxt generate`, from the pages it has just made: a new page or guide is in it by itself, with the
 * canonical address and the languages its own HTML says. public/robots.txt names it.
 */
export default defineNuxtModule({
  meta: { name: 'trik-seo' },
  setup(_options, nuxt) {
    nuxt.hook('nitro:init', (nitro) => {
      const pages: SitemapPage[] = []
      nitro.hooks.hook('prerender:generate', (route) => {
        if (route.error || !route.fileName?.endsWith('.html')) return
        const page = readPage(route.contents ?? (route.data ? Buffer.from(route.data).toString('utf8') : ''))
        if (page) pages.push(page)
      })
      nitro.hooks.hook('prerender:done', async () => {
        if (!pages.length) throw new Error('sitemap.xml: no page has a canonical address')
        await writeFile(resolve(nitro.options.output.publicDir, 'sitemap.xml'), sitemap(pages))
      })
    })
  },
})
