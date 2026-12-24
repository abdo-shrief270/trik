#!/usr/bin/env node
// Builds the plugin's zip, the same bytes every time from the same files: `node build.mjs [output.zip]`.
// Files in name order, one fixed date, stored without compression (so no zlib version changes the bytes). It refuses to build when
// the version differs between the plugin's header, its constant and readme.txt, or a file that isn't the plugin's is there.
// The seller app's build runs it (apps/web/nuxt.config.ts) and serves the zip at /downloads/trik-woocommerce.zip.
import { createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { crc32 } from 'node:zlib'

const HERE = path.dirname(fileURLToPath(import.meta.url))
const NAME = 'trik-woocommerce'
const SHIPPED = /\.(php|txt|css|js|svg|pot|po|mo)$/

export function version(root = path.join(HERE, NAME)) {
  const main = fs.readFileSync(path.join(root, `${NAME}.php`), 'utf8')
  const found = [
    /^ \* Version:\s+(\S+)$/m.exec(main)?.[1],
    /const TRIK_WC_VERSION\s*=\s*'([^']+)';/.exec(main)?.[1],
    /^Stable tag:\s*(\S+)$/m.exec(fs.readFileSync(path.join(root, 'readme.txt'), 'utf8'))?.[1],
  ]
  if (!found[0] || new Set(found).size !== 1) throw new Error(`The plugin's version differs: header ${found[0]}, constant ${found[1]}, readme.txt ${found[2]}`)
  return found[0]
}

function filesOf(dir, base = '') {
  return fs.readdirSync(dir, { withFileTypes: true }).sort((a, b) => (a.name < b.name ? -1 : 1)).flatMap((e) => {
    const name = base + e.name
    if (e.isDirectory()) return filesOf(path.join(dir, e.name), `${name}/`)
    if (!e.isFile() || !SHIPPED.test(e.name)) throw new Error(`${name} is not a file the plugin ships`)
    return [name]
  })
}

export function build(root = path.join(HERE, NAME)) {
  version(root)
  const [parts, central] = [[], []]
  let offset = 0
  const [TIME, DATE] = [0, ((2026 - 1980) << 9) | (1 << 5) | 1] // 2026-01-01 00:00
  const names = filesOf(root)
  for (const file of names) {
    const data = fs.readFileSync(path.join(root, file))
    const name = Buffer.from(`${NAME}/${file}`)
    const head = Buffer.alloc(26)
    head.writeUInt16LE(20, 0) // version needed
    head.writeUInt16LE(0x0800, 2) // names are UTF-8
    head.writeUInt16LE(0, 4) // stored
    head.writeUInt16LE(TIME, 6)
    head.writeUInt16LE(DATE, 8)
    head.writeUInt32LE(crc32(data), 10)
    head.writeUInt32LE(data.length, 14)
    head.writeUInt32LE(data.length, 18)
    head.writeUInt16LE(name.length, 22)
    const local = Buffer.concat([Buffer.from('PK\x03\x04', 'latin1'), head, name, data])
    const rest = Buffer.alloc(14)
    rest.writeUInt32LE((0o100644 << 16) >>> 0, 6)
    rest.writeUInt32LE(offset, 10)
    central.push(Buffer.concat([Buffer.from('PK\x01\x02\x14\x03', 'latin1'), head, rest, name]))
    parts.push(local)
    offset += local.length
  }
  const index = Buffer.concat(central)
  const end = Buffer.alloc(22)
  end.write('PK\x05\x06', 0, 'latin1')
  end.writeUInt16LE(names.length, 8)
  end.writeUInt16LE(names.length, 10)
  end.writeUInt32LE(index.length, 12)
  end.writeUInt32LE(offset, 16)
  return Buffer.concat([...parts, index, end])
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const out = path.resolve(process.argv[2] ?? path.join(HERE, 'dist', `${NAME}-${version()}.zip`))
  const zip = build()
  fs.mkdirSync(path.dirname(out), { recursive: true })
  fs.writeFileSync(out, zip)
  console.log(`${out}  ${version()}  ${zip.length} bytes  sha256 ${createHash('sha256').update(zip).digest('hex')}`)
}
