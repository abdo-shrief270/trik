// The built app (`pnpm generate`) on localhost:3000, as the edge serves it: a file, or the app's page for every other address.
// The browser tests run against it in CI: nothing is compiled while a test waits (playwright.config.ts).
import fs from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const DIR = fileURLToPath(new URL('../../.output/public', import.meta.url))
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.png': 'image/png', '.webp': 'image/webp' }
if (!fs.existsSync(path.join(DIR, 'index.html'))) {
  console.error('No build in .output/public: run `pnpm generate` first.')
  process.exit(1)
}

http.createServer((req, res) => {
  const at = path.join(DIR, decodeURIComponent(new URL(req.url, 'http://x').pathname))
  if (!at.startsWith(DIR)) return res.writeHead(403).end()
  const file = fs.statSync(at, { throwIfNoEntry: false })?.isFile() ? at : path.join(DIR, 'index.html')
  // a build file that is not there is a 404, never the page in place of a script (infra/edge/Caddyfile)
  if (file !== at && /^\/_(nuxt|fonts)\//.test(req.url)) return res.writeHead(404).end()
  res.writeHead(200, { 'content-type': TYPES[path.extname(file)] ?? 'application/octet-stream' })
  fs.createReadStream(file).pipe(res)
}).listen(Number(process.env.PORT ?? 3000), 'localhost')
