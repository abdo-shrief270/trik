import { describe, expect, it } from 'vitest'
import { orderNo } from '../../app/utils/format'

describe('orderNo', () => {
  it('drops the "#" stores send, so screens show "#1001" once', () => {
    expect(orderNo('#1001')).toBe('1001') // Shopify's name
    expect(orderNo('#A1B2C3D4')).toBe('A1B2C3D4') // EasyOrders' short id
    expect(orderNo('##7')).toBe('7')
  })

  it('keeps numbers without a "#" and handles empty values', () => {
    expect(orderNo('1001')).toBe('1001')
    expect(orderNo(1001)).toBe('1001')
    expect(orderNo(null)).toBe('')
    expect(orderNo(undefined)).toBe('')
  })
})
