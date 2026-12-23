import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const app = join(import.meta.dirname, '../../app')
const files = readdirSync(app, { recursive: true, encoding: 'utf8' }).filter((f) => /\.(vue|ts)$/.test(f) && !f.startsWith('types'))
const calls = files.flatMap((f) => readFileSync(join(app, f), 'utf8').split('\n').filter((line) => /\.(GET|POST|PUT|PATCH|DELETE)\('/.test(line)).map((line) => ({ f, line })))

describe('requests to the API', () => {
  it("stay under /admin: HQ's host serves nothing else, and its plain 404 signs staff out", () => {
    expect(calls.length).toBeGreaterThan(80)
    for (const { f, line } of calls) for (const m of line.matchAll(/\.(?:GET|POST|PUT|PATCH|DELETE)\('([^']+)'/g)) expect(m[1], f).toMatch(/^\/admin\//)
  })

  it('send what was on screen when the button was pressed: adminCall runs the call again after the code, so a change reads nothing live', () => {
    const writes = calls.filter(({ line }) => /\.(POST|PUT|PATCH|DELETE)\('/.test(line) && !line.includes("/preview'") && !line.includes("'/admin/session'"))
    expect(writes.length).toBeGreaterThan(35)
    for (const { f, line } of writes) expect(line.slice(line.search(/\.(POST|PUT|PATCH|DELETE)\('/)), f).not.toMatch(/\.value|\bform\.|upd\./)
  })
})
