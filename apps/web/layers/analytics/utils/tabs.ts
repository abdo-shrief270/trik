import type { FeatureView } from '../../../app/utils/features'

/** The reports, in the order of the tab strip. */
export const REPORTS = ['dashboard', 'profit', 'confirmation', 'funnel', 'couriers', 'agents', 'campaigns', 'ads', 'costs', 'results'] as const
export type ReportId = (typeof REPORTS)[number]

const RULES: Record<ReportId, { to: string; permission: string[]; features: string[] }> = {
  dashboard: { to: '/reports', permission: ['analytics.reports.view'], features: ['reports'] },
  profit: { to: '/reports/profit', permission: ['profit.finance.read'], features: ['profit'] },
  confirmation: { to: '/reports/confirmation', permission: ['analytics.reports.view'], features: ['orders'] },
  funnel: { to: '/reports/funnel', permission: ['analytics.reports.view'], features: ['reports'] },
  couriers: { to: '/reports/couriers', permission: ['couriers.scorecard.view'], features: ['couriers'] },
  agents: { to: '/reports/agents', permission: ['analytics.performance.view', 'analytics.reports.view'], features: ['reports'] },
  campaigns: { to: '/reports/campaigns', permission: ['analytics.reports.view'], features: ['reports'] },
  ads: { to: '/reports/ads', permission: ['profit.finance.read'], features: ['profit', 'ad_spend'] },
  costs: { to: '/reports/costs', permission: ['analytics.reports.view'], features: ['reports'] },
  results: { to: '/results', permission: ['analytics.reports.view'], features: [] },
}

/**
 * The reports this member may open here. A report whose feature is locked or coming soon keeps its tab (its page says why);
 * a hidden one is left out. The API still decides on every request.
 */
export function reportTabs(can: (permission: string) => boolean, view: (feature: string) => FeatureView): { id: ReportId; to: string }[] {
  const tabs = REPORTS.filter((id) => RULES[id].permission.some(can) && RULES[id].features.every((f) => view(f) !== 'hidden')).map((id) => ({ id, to: RULES[id].to }))
  // where the reports area is off but supervision is on, the team tab opens the live view
  if (!tabs.some((t) => t.id === 'agents')) {
    const first = teamPages(can, view)[0]
    if (first) tabs.splice(tabs.filter((t) => REPORTS.indexOf(t.id) < REPORTS.indexOf('agents')).length, 0, { id: 'agents', to: first.to })
  }
  return tabs
}

export type TeamPage = 'performance' | 'live' | 'quality'
/** The pages under "Team": performance, the live view, quality and targets (someone who answers customers sees their own there). */
export function teamPages(can: (permission: string) => boolean, view: (feature: string) => FeatureView): { id: TeamPage; to: string }[] {
  const supervision = view('supervision') !== 'hidden'
  return [
    ...(view('reports') !== 'hidden' && (can('analytics.performance.view') || can('analytics.reports.view')) ? [{ id: 'performance' as const, to: '/reports/agents' }] : []),
    ...(supervision && can('team.supervision.view') ? [{ id: 'live' as const, to: '/reports/agents/live' }] : []),
    ...(supervision && (can('team.quality.view') || can('team.targets.view') || can('inbox.conversations.reply')) ? [{ id: 'quality' as const, to: '/reports/agents/quality' }] : []),
  ]
}
