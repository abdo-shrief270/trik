import { readFileSync } from 'node:fs'
import { expect, it } from 'vitest'

const config = readFileSync('shopify.app.embedded.toml', 'utf8')
const list = (key: string): string[] => {
  const found = new RegExp(`^${key} = (\\[.*\\])$`, 'm').exec(config)?.[1]
  return JSON.parse(found ?? 'null') as string[]
}

// Shopify refuses to deploy an app with a theme extension that doesn't say which servers it calls (since 2026-12-08).
it('declares every server the extensions call from a shop\'s pages', () => {
  const api = /export const API = '([^']+)'/.exec(readFileSync('extensions/thank-you/src/ThankYou.tsx', 'utf8'))?.[1]
  expect(api).toBeTruthy()
  expect(list('allowed_sources')).toEqual([api])
})

it('names only our own hosts for links: no scheme, no path, and never wa.me', () => {
  for (const host of list('allowed_navigation_hosts')) expect(host).toMatch(/^[a-z]+\.trik\.chat$/)
})
