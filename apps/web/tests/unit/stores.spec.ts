import { describe, expect, it } from 'vitest'
import { STORE_SETTINGS, backfillView, claimProblem, defaultSheetColumns, deliveryError, deliveryTone, healthKey, linkProblem, platformName, returnNotice, sheetColumnsProblem, spreadsheetId } from '../../layers/settings/utils/stores'
import { eventLook, eventView } from '../../layers/confirmations/utils/board'

describe('backfillView', () => {
  it('says where the import stands', () => {
    expect(backfillView({ status: 'running' })).toMatchObject({ key: 'preparing', busy: true })
    expect(backfillView({ status: 'importing', imported: 120 })).toMatchObject({ key: 'importing', params: { n: 120 }, busy: true })
    expect(backfillView({ status: 'done', imported: 340, skipped: 0 })).toMatchObject({ key: 'done', tone: 'success' })
    expect(backfillView({ status: 'done', imported: 340, skipped: 4 })).toMatchObject({ key: 'doneSkipped', params: { n: 340, skipped: 4 } })
    expect(backfillView({ status: 'failed', error: 'x' })).toMatchObject({ key: 'failed', tone: 'danger', busy: false })
    expect(backfillView({ status: 'unsupported' }).key).toBe('unsupported')
    expect(backfillView(undefined).key).toBe('none')
  })
})

describe('returnNotice', () => {
  it('reads what the platforms send back', () => {
    expect(returnNotice({ shopify: 'connected', store: 'x' })).toEqual({ kind: 'success', key: 'stores.connected.shopify' })
    expect(returnNotice({ easyorders: 'connected' })).toEqual({ kind: 'success', key: 'stores.connected.easyorders' })
    expect(returnNotice({ shopify_error: 'store-connected-elsewhere' })).toEqual({ kind: 'error', key: 'stores.errors.store-connected-elsewhere' })
    expect(returnNotice({ shopify_error: '<script>' })).toEqual({ kind: 'error', key: 'stores.errors.shopify-error' })
    expect(returnNotice({ connect: 'shopify', shop: 'laila.myshopify.com' })).toEqual({ kind: 'connect', shop: 'laila.myshopify.com', claim: false })
    expect(returnNotice({ connect: 'shopify', shop: 'evil.com' })).toBeNull()
    expect(returnNotice({})).toBeNull()
  })

  it('reads what WooCommerce and Google send back', () => {
    expect(returnNotice({ woocommerce: 'connected' })).toEqual({ kind: 'success', key: 'stores.connected.woocommerce' })
    expect(returnNotice({ sheets: 'connected', store: '0193c5a2-7c1e-7d3a-9b1f-2a3b4c5d6e7f' })).toEqual({ kind: 'sheet', store: '0193c5a2-7c1e-7d3a-9b1f-2a3b4c5d6e7f' })
    expect(returnNotice({ sheets: 'connected', store: '../evil' })).toBeNull()
    expect(returnNotice({ sheets_error: 'denied' })).toEqual({ kind: 'error', key: 'stores.sheetsErrors.denied' })
    expect(returnNotice({ sheets_error: '<img>' })).toEqual({ kind: 'error', key: 'stores.sheetsErrors.google-error' })
    expect(returnNotice({ woocommerce_error: 'not-received' })).toEqual({ kind: 'error', key: 'stores.wooErrors.not-received' })
    expect(returnNotice({ woocommerce_error: '<b>' })).toEqual({ kind: 'error', key: 'stores.wooErrors.expired' })
  })

  it('knows the page inside Shopify asks to link its shop', () => {
    const link = 'A1b2'.repeat(10)
    expect(returnNotice({ connect: 'shopify', shop: 'laila.myshopify.com', link })).toEqual({ kind: 'link', shop: 'laila.myshopify.com', link })
    expect(returnNotice({ connect: 'shopify', shop: 'evil.com', link })).toBeNull()
    expect(returnNotice({ connect: 'shopify', shop: 'laila.myshopify.com', link: '../x' })).toEqual({ kind: 'connect', shop: 'laila.myshopify.com', claim: false })
    expect(['store-connected-elsewhere', 'forbidden', 'not-found', 'link-not-found', 'shop-mismatch', undefined].map(linkProblem))
      .toEqual(['stores.claim.elsewhere', 'stores.claim.forbidden', 'stores.link.off', 'stores.link.expired', 'stores.link.expired', 'stores.link.expired'])
  })

  it('knows an install from Shopify waits to be claimed in this browser', () => {
    expect(returnNotice({ connect: 'shopify', shop: 'laila.myshopify.com', claim: '1' })).toEqual({ kind: 'connect', shop: 'laila.myshopify.com', claim: true })
    expect(returnNotice({ connect: 'shopify', shop: 'evil.com', claim: '1' })).toBeNull()
    expect(returnNotice({ shopify: 'open', shop: 'laila.myshopify.com' })).toBeNull()
  })

  it('explains a failed claim and whether connecting again can fix it', () => {
    expect(claimProblem('install-not-found')).toEqual({ key: 'stores.claim.expired', retry: true })
    expect(claimProblem('shop-mismatch')).toEqual({ key: 'stores.claim.wrongShop', retry: true })
    expect(claimProblem('store-connected-elsewhere')).toEqual({ key: 'stores.claim.elsewhere', retry: false })
    expect(claimProblem('forbidden')).toEqual({ key: 'stores.claim.forbidden', retry: false })
  })
})

describe('connectors', () => {
  it('names the store problem in plain words, never a raw code', () => {
    expect(healthKey({ last_error: null })).toBeNull()
    expect(healthKey({ last_error: 'credentials-rejected' })).toBe('stores.health.credentials-rejected')
    expect(healthKey({ last_error: 'something-new' })).toBe('stores.health.store-error')
    expect(healthKey({ last_error: 'response-too-large' })).toBe('stores.health.response-too-large')
  })

  it('checks a sheet set-up before sending it', () => {
    expect(spreadsheetId('https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789/edit#gid=0')).toBe('1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789')
    expect(spreadsheetId('hello')).toBeNull()
    expect(sheetColumnsProblem(defaultSheetColumns())).toBeNull()
    expect(sheetColumnsProblem({ order_number: 'A' })).toBe('needsNumberAndStatus')
    expect(sheetColumnsProblem({ order_number: 'A', status: 'A' })).toBe('sameColumn')
  })

  it('explains webhook deliveries', () => {
    expect(deliveryTone('delivered')).toBe('success')
    expect(deliveryTone('pending')).toBe('info')
    expect(deliveryError('http-503')).toEqual({ key: 'stores.dev.error.http', params: { status: '503' } })
    expect(deliveryError('redirect-not-followed')?.key).toBe('stores.dev.error.redirect-not-followed')
    expect(deliveryError('response-too-large')?.key).toBe('stores.dev.error.response-too-large')
    expect(deliveryError(null)).toBeNull()
  })
})

describe('stores', () => {
  it('names platforms and their settings', () => {
    expect(platformName('easyorders')).toBe('EasyOrders')
    expect(STORE_SETTINGS.shopify).toContain('cancel_in_store')
    expect(STORE_SETTINGS.easyorders).not.toContain('cancel_in_store')
    expect(STORE_SETTINGS.shopify).toContain('write_fulfillment')
    expect(platformName('woocommerce')).toBe('WooCommerce')
    expect(platformName('sheets')).toBe('Google Sheets')
    expect(STORE_SETTINGS.custom).toEqual([])
  })

  it('labels the new timeline entries', () => {
    expect(eventView({ type: 'store_updated', data: { store: 'shopify', what: ['tag:trik-confirmed'] } })).toEqual({ key: 'board.event.store_updated', params: { store: 'shopify' } })
    // a change the store has, one it only has a note of, and one it refused
    expect(eventView({ type: 'store_updated', data: { store: 'shopify', what: ['items'] } }).key).toBe('board.event.store_wrote.items')
    expect(eventView({ type: 'store_updated', data: { store: 'easyorders', what: ['payment-note'] } })).toEqual({ key: 'board.event.store_wrote.payment-note', params: { store: 'easyorders' } })
    expect(eventLook('store_updated', { what: ['payment-note'] }).tone).toBe('warning')
    expect(eventView({ type: 'store_update_failed', data: { store: 'shopify', what: 'items', reason: 'changed-in-store' } }).key).toBe('board.event.store_refused.changed-in-store')
    expect(eventView({ type: 'store_update_failed', data: { store: 'shopify', what: 'status', error: 'x' } }).key).toBe('board.event.store_update_failed')
    expect(eventLook('courier_amount_differs').tone).toBe('danger')
    expect(eventView({ type: 'risk_flagged', data: { score: 72 } })).toEqual({ key: 'board.event.risk_flagged', params: { score: '72' } })
    expect(eventView({ type: 'confirmation_reply', data: { action: 'confirm' } }).params).toEqual({ action: 'confirm' })
  })
})
