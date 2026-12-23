import { mountSuspended } from '@nuxt/test-utils/runtime'
import { describe, expect, it } from 'vitest'
import ReportChart from '../../layers/analytics/components/ReportChart.vue'

const days = [{ date: '2026-12-20', values: [38, 4, 0] }, { date: '2026-12-21', values: [29, 5, 6] }, { date: '2026-12-22', values: [0, 0, 0] }]
const series = [{ id: 'a', label: 'Confirmed', fill: 'success' as const }, { id: 'b', label: 'Cancelled', fill: 'danger' as const }, { id: 'c', label: 'Open', fill: 'muted' as const }]
const mount = () => mountSuspended(ReportChart, { props: { title: 'Day by day', label: 'Orders per day', days, series, format: (v: number) => `n${v}` } })

describe('ReportChart', () => {
  it('reads each day out from the keyboard, and stops at the ends', async () => {
    const chart = await mount()
    const svg = chart.get('svg[role=img]')
    expect(svg.attributes('aria-label')).toBe('Orders per day')
    await svg.trigger('keydown', { key: 'Home' })
    expect(chart.get('[aria-live]').text()).toContain('n38')
    await svg.trigger('keydown', { key: 'ArrowRight' })
    expect(chart.get('[aria-live]').text()).toMatch(/n29.*n5.*n6/)
    await svg.trigger('keydown', { key: 'End' })
    await svg.trigger('keydown', { key: 'ArrowRight' })
    expect(chart.get('[aria-live]').text()).toContain('n0')
    await svg.trigger('keydown', { key: 'Escape' })
    expect(chart.get('[aria-live]').text()).toBe('')
  })
  it('draws nothing, and does not break, without a single day', async () => {
    const chart = await mountSuspended(ReportChart, { props: { title: 'Day by day', label: 'Orders per day', days: [], series: series.slice(0, 1), format: String, peak: true } })
    expect(chart.get('svg[role=img]').findAll('text')).toHaveLength(1)
    await chart.get('svg[role=img]').trigger('keydown', { key: 'ArrowRight' })
    expect(chart.get('[aria-live]').text()).toBe('')
  })
  it('says "–" for a day without numbers, never 0', async () => {
    const chart = await mountSuspended(ReportChart, { props: { title: 'Profit', label: 'Profit per day', days: [{ date: '2026-12-20', values: [-5] }, { date: '2026-12-21', values: [] }], series: series.slice(0, 1), format: (v: number) => `n${v}` } })
    await chart.get('svg[role=img]').trigger('keydown', { key: 'End' })
    expect(chart.get('[aria-live]').text()).toContain('–')
    await chart.get('button[aria-pressed]').trigger('click')
    expect(chart.findAll('tbody tr').map((r) => r.text().at(-1))).toEqual(['–', '5'])
  })
  it('names its series, and shows the same days as a table', async () => {
    const chart = await mount()
    expect(chart.text()).toContain('Cancelled')
    await chart.get('button[aria-pressed]').trigger('click')
    expect(chart.findAll('tbody tr')).toHaveLength(3)
    expect(chart.get('tbody tr:last-child').text()).toContain('n38')
  })
})
