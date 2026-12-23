import type { Component, ComputedRef, InjectionKey, Ref } from 'vue'

/**
 * What a layout tells UiFrame, and what UiFrame tells the layout back (provide / inject):
 *
 * - `sideHead`: the component at the top of every side panel (the seller app's workspace switcher; HQ's name, Staff
 *   tag and search). The kit does not know the session, so the layout hands it over.
 * - `frames` / `sides`: how many UiFrames are mounted, and how many of them have a side panel. The layout uses them
 *   to show what the frame would otherwise hold (the workspace in the rail, the phone top bar) only on pages that
 *   are not built on UiFrame yet.
 */
export interface FrameHost {
  sideHead?: Component
  frames: Ref<number>
  sides: Ref<number>
}
export const UI_FRAME_HOST: InjectionKey<FrameHost> = Symbol('ui-frame-host')

/** UiFrame tells UiEndPanel whether the end panel is folded into a drawer or sheet, and how to close it. */
export const UI_FRAME_ASIDE: InjectionKey<{ folded: ComputedRef<boolean>; close: () => void }> = Symbol('ui-frame-aside')

/** The rail's tone, for its items: `light` in the seller app, `night` in Trik HQ. */
export const UI_RAIL_TONE: InjectionKey<'light' | 'night'> = Symbol('ui-rail-tone')

/** Where the side and end panels sit beside the page (`desk`, 1200 px) and where the rail gives way to the phone tabs (`md`). */
export const FRAME_QUERY = { desk: '(min-width: 75rem)', tablet: '(min-width: 48rem)' } as const

/** The layout of a UiFrame at a viewport: which columns are inline and which open from a button. */
export function frameLayout(desk: boolean, tablet: boolean): { side: 'inline' | 'drawer' | 'sheet'; aside: 'inline' | 'drawer' | 'sheet' } {
  if (desk) return { side: 'inline', aside: 'inline' }
  return tablet ? { side: 'drawer', aside: 'drawer' } : { side: 'sheet', aside: 'sheet' }
}
