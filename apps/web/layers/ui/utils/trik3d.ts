/**
 * The WebGL part of UiTrik3D: the three-tick mark as soft extruded solids, and a small parcel. Loaded on demand
 * (UiTrik3D imports this file dynamically, so `three` is its own chunk and never in the first bundle). Geometry is
 * built in code: no model, no texture. Colours come in from the tokens (UiTrik3D reads the CSS variables).
 */
import {
  AmbientLight, BoxGeometry, CircleGeometry, CylinderGeometry, DirectionalLight, ExtrudeGeometry, Group, Mesh, MeshBasicMaterial, MeshLambertMaterial,
  PerspectiveCamera, Scene, Shape, WebGLRenderer,
  type BufferGeometry, type Material,
} from 'three'

export type TrikScene = 'mark' | 'parcel' | 'success' | 'empty'
export interface TrikPalette {
  slab: string; slabShade: string; tick1: string; tick2: string; lime: string; limeShade: string
  parcelTop: string; parcelLit: string; parcelShade: string; ground: string; ink: string
}
export interface TrikHandle {
  /** Pointer position over the drawing, -1…1 on each axis (0, 0: the centre). The drawing leans toward it. */
  pointer: (x: number, y: number) => void
  start: () => void
  stop: () => void
  dispose: () => void
}

const DEG = Math.PI / 180

function roundedSquare(size: number, radius: number): Shape {
  const h = size / 2
  const s = new Shape()
  s.moveTo(-h + radius, -h)
  s.lineTo(h - radius, -h)
  s.quadraticCurveTo(h, -h, h, -h + radius)
  s.lineTo(h, h - radius)
  s.quadraticCurveTo(h, h, h - radius, h)
  s.lineTo(-h + radius, h)
  s.quadraticCurveTo(-h, h, -h, h - radius)
  s.lineTo(-h, -h + radius)
  s.quadraticCurveTo(-h, -h, -h + radius, -h)
  return s
}

/** The scene is small and fixed: everything made here is tracked, so dispose() frees all of it. */
export function mountTrik3D(canvas: HTMLCanvasElement, options: { scene: TrikScene; palette: TrikPalette; size: number; still?: boolean }): TrikHandle {
  const geometries: BufferGeometry[] = []
  const materials: Material[] = []
  const lambert = (color: string) => { const m = new MeshLambertMaterial({ color }); materials.push(m); return m }
  const flat = (color: string) => { const m = new MeshBasicMaterial({ color }); materials.push(m); return m }
  const keep = <G extends BufferGeometry>(g: G) => { geometries.push(g); return g }

  const renderer = new WebGLRenderer({ canvas, alpha: true, antialias: true, powerPreference: 'low-power' })
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2))
  renderer.setSize(options.size, options.size, false)

  const scene = new Scene()
  const camera = new PerspectiveCamera(28, 1, 0.1, 100)
  camera.position.set(0, 0, 9.2)
  // light from the top, at the reading start of an LTR page (the drawing is never mirrored)
  scene.add(new AmbientLight(0xffffff, 1.55))
  const sun = new DirectionalLight(0xffffff, 1.9)
  sun.position.set(-3, 6, 5)
  scene.add(sun)

  const body = new Group() // what turns, leans and floats
  scene.add(body)
  const ground = new Mesh(keep(new CircleGeometry(1.5, 40)), flat(options.palette.ground))
  // one flat shape under the drawing, seen from the front: an ellipse behind it
  ground.scale.set(1, 0.2, 1)
  scene.add(ground)

  let third: Group | null = null
  const isMark = options.scene === 'mark' || options.scene === 'success'
  if (isMark) {
    // the app tile, lying down: a rounded slab with the three ticks raised above it
    const slab = new Mesh(keep(new ExtrudeGeometry(roundedSquare(3, 0.84), { depth: 0.55, bevelEnabled: true, bevelSize: 0.06, bevelThickness: 0.06, bevelSegments: 3, curveSegments: 10 })), [lambert(options.palette.slab), lambert(options.palette.slabShade)])
    slab.position.z = -0.55
    body.add(slab)
    // the logo's strokes on its 56 × 36 grid, scaled onto the tile
    const k = 0.042
    const at = (x: number, y: number): [number, number] => [(x - 27) * k, (18 - y) * k]
    const tick = (dx: number, color: string, shade: string) => {
      const g = new Group()
      const top = lambert(color)
      const side = lambert(shade)
      const arm = (a: [number, number], b: [number, number]) => {
        const len = Math.hypot(b[0] - a[0], b[1] - a[1])
        const m = new Mesh(keep(new BoxGeometry(len, 0.25, 0.24)), [side, side, side, side, top, side])
        m.position.set((a[0] + b[0]) / 2, (a[1] + b[1]) / 2, 0.12)
        m.rotation.z = Math.atan2(b[1] - a[1], b[0] - a[0])
        g.add(m)
      }
      const cap = (p: [number, number]) => {
        // a hair taller than the arms, so the two tops never fight for the same pixels
        const m = new Mesh(keep(new CylinderGeometry(0.125, 0.125, 0.244, 20)), [side, top, side])
        m.rotation.x = 90 * DEG
        m.position.set(p[0], p[1], 0.122)
        g.add(m)
      }
      const [a, b, c] = [at(3 + dx, 19), at(11 + dx, 27), at(27 + dx, 9)]
      arm(a, b); arm(b, c); cap(a); cap(b); cap(c)
      g.position.z = 0.1
      body.add(g)
      return g
    }
    tick(0, options.palette.tick1, options.palette.slabShade)
    tick(12, options.palette.tick2, options.palette.slabShade)
    third = tick(24, options.palette.lime, options.palette.limeShade)
    body.rotation.set(-40 * DEG, 0, -16 * DEG)
    ground.position.set(0.2, -1.5, -1.2)
  } else {
    // a parcel: three tones, a tape strip over the top and down the front, a lime sticker with one tick
    const top = lambert(options.palette.parcelTop)
    const lit = lambert(options.palette.parcelLit)
    const shade = lambert(options.palette.parcelShade)
    const box = new Mesh(keep(new BoxGeometry(2.3, 1.55, 2.3)), [shade, shade, top, shade, lit, shade])
    body.add(box)
    const tape = lambert(options.palette.slab)
    const over = new Mesh(keep(new BoxGeometry(0.46, 0.03, 2.32)), tape)
    over.position.y = 0.785
    body.add(over)
    const down = new Mesh(keep(new BoxGeometry(0.46, 0.5, 0.03)), lambert(options.palette.slabShade))
    down.position.set(0, 0.53, 1.16)
    body.add(down)
    const sticker = new Mesh(keep(new BoxGeometry(0.78, 0.78, 0.03)), flat(options.palette.lime))
    sticker.position.set(0.5, -0.2, 1.16)
    body.add(sticker)
    const ink = flat(options.palette.ink)
    const stroke = (x: number, y: number, len: number, angle: number) => {
      const m = new Mesh(keep(new BoxGeometry(len, 0.09, 0.02)), ink)
      m.position.set(0.5 + x, -0.2 + y, 1.185)
      m.rotation.z = angle * DEG
      body.add(m)
    }
    stroke(-0.13, -0.08, 0.26, -45)
    stroke(0.1, 0.03, 0.52, 55)
    body.rotation.set(26 * DEG, -38 * DEG, 0)
    ground.position.set(0.25, -1.3, -1.6)
    ground.scale.set(1.15, 0.2, 1)
  }

  const base = { x: body.rotation.x, y: body.rotation.y, z: body.rotation.z }
  const lean = { x: 0, y: 0, tx: 0, ty: 0 }
  const floats = options.scene !== 'parcel' && !options.still
  let frame = 0
  let began = 0
  let running = false

  function draw(now: number) {
    if (!began) began = now
    const t = (now - began) / 1000
    // lean toward the pointer (at most 6° and 10°), easing in
    lean.x += (lean.tx - lean.x) * 0.12
    lean.y += (lean.ty - lean.y) * 0.12
    const turn = options.still ? 0 : Math.sin(t * 0.5) * 7 * DEG // a slow turn, there and back
    body.rotation.x = base.x + lean.x * 6 * DEG
    if (isMark) { body.rotation.z = base.z + turn; body.rotation.y = base.y + lean.y * 10 * DEG }
    else body.rotation.y = base.y + turn + lean.y * 10 * DEG
    // floats 5 px over 4 seconds; the shadow tightens as it rises
    const lift = floats ? (Math.sin((t * Math.PI) / 2) + 1) / 2 : 0
    body.position.y = lift * 0.12
    const tight = 1 - lift * 0.1
    ground.scale.x = (isMark ? 1 : 1.15) * tight
    // "success": the third tick draws once, 400 ms
    if (third && options.scene === 'success' && !options.still) {
      const p = Math.min(1, Math.max(0, (t - 0.3) / 0.4))
      const eased = p >= 1 ? 1 : 1 - 2 ** (-10 * p)
      third.scale.set(Math.max(0.001, eased), 1, 1)
      third.position.x = -(1 - eased) * 0.5
    }
    renderer.render(scene, camera)
    if (running && !options.still) frame = requestAnimationFrame(draw)
  }

  return {
    pointer(x, y) { lean.tx = Math.max(-1, Math.min(1, y)); lean.ty = Math.max(-1, Math.min(1, x)); if (options.still && running) draw(performance.now()) },
    start() {
      if (running) return
      running = true
      frame = requestAnimationFrame(draw)
    },
    stop() {
      running = false
      if (frame) cancelAnimationFrame(frame)
      frame = 0
    },
    dispose() {
      running = false
      if (frame) cancelAnimationFrame(frame)
      geometries.forEach((g) => g.dispose())
      materials.forEach((m) => m.dispose())
      renderer.dispose()
      renderer.forceContextLoss()
    },
  }
}
