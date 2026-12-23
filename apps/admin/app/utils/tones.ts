import type { ChipTone } from '../../../web/layers/ui/utils/kit'

/** The older badge tones as chip tones. Never `trik`: lime is only for a confirmed order. */
export function chipOf(tone: string): ChipTone {
  return ({ success: 'ok', warning: 'warn', danger: 'bad', info: 'info', indigo: 'info' } as Record<string, ChipTone>)[tone] ?? 'mute'
}

/** A number's or a store's connection status. */
export function connectionTone(status: string): ChipTone {
  return status === 'active' ? 'ok' : status === 'error' || status === 'failed' ? 'bad' : status === 'pending' || status === 'connecting' ? 'warn' : 'mute'
}
