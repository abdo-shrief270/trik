/**
 * What reaches a person, per event and channel (S1), from `GET /notifications/preferences`: the draft the page edits
 * and the body it sends. Tested in tests/unit/settingsProfile.spec.ts.
 */
import type { components } from '~/types/api'

export type NotificationPreferences = components['schemas']['NotificationPreferences']
export type NotificationEvent = NotificationPreferences['events'][number]['event']
export const NOTIFICATION_CHANNELS = ['in_app', 'sound', 'email', 'push'] as const
export type NotificationChannel = (typeof NOTIFICATION_CHANNELS)[number]
export type ChannelChoice = Record<NotificationChannel, boolean>

/** The events with a row here. The daily summary has its own page (report emails), so it is not repeated. */
export const eventsShown = (prefs: NotificationPreferences | null | undefined): NotificationEvent[] =>
  (prefs?.events ?? []).map((e) => e.event).filter((e) => e !== 'daily_summary')

/** Can this channel be chosen today? The API keeps the others for when they ship. */
export const channelDelivered = (prefs: NotificationPreferences | null | undefined, channel: NotificationChannel): boolean =>
  !!prefs?.delivered_channels.includes(channel)

/** One field per event, so the save bar counts events, not boxes. */
export function prefsDraft(prefs: NotificationPreferences): Record<string, ChannelChoice> {
  return Object.fromEntries(prefs.events.map((e) => [e.event, { in_app: e.in_app, sound: e.sound, email: e.email, push: e.push }]))
}

/** The names of the channels that are on, in order (the phone's one line under an event). */
export const channelsOn = (choice: ChannelChoice | undefined, delivered: (c: NotificationChannel) => boolean): NotificationChannel[] =>
  choice ? NOTIFICATION_CHANNELS.filter((c) => choice[c] && delivered(c)) : []
