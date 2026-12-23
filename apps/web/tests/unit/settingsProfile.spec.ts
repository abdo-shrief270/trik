import { describe, expect, it } from 'vitest'
import { channelDelivered, channelsOn, eventsShown, prefsDraft, type NotificationPreferences } from '../../layers/settings/utils/notificationPrefs'

const prefs = {
  events: [
    { event: 'assigned', kind: 'assignment', in_app: true, sound: true, email: false, push: false },
    { event: 'daily_summary', kind: 'system', in_app: false, sound: false, email: true, push: false },
  ], delivered_channels: ['in_app', 'sound'],
} as unknown as NotificationPreferences

describe('notification preferences (S1)', () => {
  it('leaves the daily summary to its own page, and keeps one field per event', () => {
    expect(eventsShown(prefs)).toEqual(['assigned'])
    expect(eventsShown(null)).toEqual([])
    expect(prefsDraft(prefs).assigned).toEqual({ in_app: true, sound: true, email: false, push: false })
  })
  it('offers only the channels that are delivered today', () => {
    expect(channelDelivered(prefs, 'sound')).toBe(true)
    expect(channelDelivered(prefs, 'push')).toBe(false)
    expect(channelsOn({ in_app: true, sound: false, email: true, push: true }, (c) => channelDelivered(prefs, c))).toEqual(['in_app'])
    expect(channelsOn(undefined, () => true)).toEqual([])
  })
})
