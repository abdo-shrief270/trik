import { describe, expect, it } from 'vitest'
import { placeMenu } from '../../layers/ui/utils/kit'

const win = { width: 1000, height: 800 }
const panel = { width: 200, height: 100 }
const at = (left: number, top: number) => ({ left, top, width: 40, height: 20 })
describe('a menu lifted out of a box that would clip it', () => {
  it('opens below, from the side the language starts at', () => {
    expect(placeMenu(at(300, 100), panel, win, 'start', false)).toEqual({ left: 300, top: 126 })
    expect(placeMenu(at(300, 100), panel, win, 'start', true)).toEqual({ left: 140, top: 126 })
    expect(placeMenu(at(300, 100), panel, win, 'end', false)).toEqual({ left: 140, top: 126 })
  })
  it('turns up at the bottom of the window, and stays inside it', () => {
    expect(placeMenu(at(300, 760), panel, win, 'start', false).top).toBe(654)
    expect(placeMenu(at(980, 100), panel, win, 'start', false).left).toBe(792)
    expect(placeMenu(at(0, 100), panel, win, 'end', false).left).toBe(8)
  })
  it('sits beside the trigger when asked to', () => {
    expect(placeMenu(at(300, 100), panel, win, 'side', false)).toEqual({ left: 346, top: 100 })
    expect(placeMenu(at(300, 100), panel, win, 'side', true)).toEqual({ left: 94, top: 100 })
  })
})
