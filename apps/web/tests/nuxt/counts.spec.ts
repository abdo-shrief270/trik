import { expect, it } from 'vitest'
import { useNuxtApp } from '#imports'

it('counts in words that agree with the number, in both languages', async () => {
  const { $i18n } = useNuxtApp()
  const say = (n: number) => $i18n.t('campaigns.customers', { n: String(n) }, n)
  await $i18n.setLocale('en')
  expect([0, 1, 2, 11].map(say)).toEqual(['0 customers', '1 customer', '2 customers', '11 customers'])
  expect($i18n.t('stores.backfill.done', { n: 1, since: 'May' })).toBe('1 order imported since May') // a bare number counts by itself
  await $i18n.setLocale('ar')
  expect([0, 1, 2, 3, 11].map(say)).toEqual(['0 عميل', 'عميل واحد', 'عميلين', '3 عملاء', '11 عميل'])
})
