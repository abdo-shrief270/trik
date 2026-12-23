/** Pure helpers for files in a chat: what WhatsApp takes, how a file shows, what a failed upload says. */
import type { components } from '../../../app/types/api'

export type MediaFile = components['schemas']['MediaFile']

/** What the file picker offers: the types WhatsApp accepts (the API reads the bytes and decides). */
export const ATTACH_ACCEPT = 'image/jpeg,image/png,video/mp4,video/3gpp,audio/aac,audio/amr,audio/mpeg,audio/mp4,audio/ogg,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt'
export const CAPTION_MAX = 1024

/** "240 KB", "3.4 MB" (Western digits come from the caller's formatter). */
export function fileSize(bytes: number | null | undefined, format: (n: number) => string): string {
  if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) return ''
  if (bytes < 1024 * 1024) return `${format(Math.max(1, Math.round(bytes / 1024)))} KB`
  return `${format(Math.round((bytes / 1024 / 1024) * 10) / 10)} MB`
}

/** Can its bytes be asked for? Only a clean file has a link; anything else shows its status in words. */
export const fileReady = (f: Pick<MediaFile, 'id' | 'status'> | null | undefined): boolean => !!f?.id && f.status === 'clean'
/** Still on its way (the scan or the download): worth asking again. */
export const fileWaiting = (f: Pick<MediaFile, 'status'> | null | undefined): boolean => f?.status === 'pending' || f?.status === 'downloading'

const CODES = ['media-type-not-allowed', 'media-too-large', 'media-empty', 'media-quota-reached', 'media-quarantined', 'media-scan-failed', 'media-deleted'] as const
/** The i18n key (under `inbox.attach.errors`) of a refused file, or null when the general message fits better. */
export const attachErrorKey = (code: string | null | undefined): string | null => ((CODES as readonly string[]).includes(code ?? '') ? `inbox.attach.errors.${code}` : null)

/** The address of a picture kept elsewhere, only when it is https; null for anything else. */
export function pictureUrl(raw: string | null | undefined): string | null {
  try {
    const url = new URL(raw ?? '')
    return url.protocol === 'https:' && !url.username && !url.password ? url.href : null
  } catch {
    return null
  }
}
