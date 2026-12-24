import { resolve } from 'node:path'
import { themeCheckRun } from '@shopify/theme-check-node'
import { expect, it } from 'vitest'

it('the theme extension passes Shopify\'s own checks', async () => {
  const { offenses } = await themeCheckRun(resolve('extensions/whatsapp-button'), resolve('extensions/whatsapp-button/.theme-check.yml'))
  expect(offenses.map((o) => `${o.check}: ${o.message} (${o.uri.split('/').pop()})`)).toEqual([])
}, 30_000)
