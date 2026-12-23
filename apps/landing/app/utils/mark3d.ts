/**
 * The WebGL part of TrikMark3D: the three ticks as soft extruded solids, standing free (the landing's hero and
 * closing band). Adapted from the kit's scene (apps/web/layers/ui/utils/trik3d.ts): the same strokes, the same three
 * tones per solid and one ground shadow, without the tile. Loaded on demand, so `three` is its own chunk and never
 * in the first bundle. Geometry is built in code: no model, no texture. Colours come in from the tokens.
 */
import {
  AmbientLight, BoxGeometry, CircleGeometry, CylinderGeometry, DirectionalLight, Group, Mesh, MeshBasicMaterial, MeshLambertMaterial,
  PerspectiveCamera, Scene, WebGLRenderer,
  type BufferGeometry, type Material,
} from 'three'

export interface MarkPalette {
  /** Lit face of each tick, first to third. */
  top: [string, string, string]
  /** Their sides in shade. */
  side: [string, string, string]
  ground: string
  groundOpacity: number
}
export interface MarkHandle {
  /** Pointer position over the drawing, -1…1 on each axis (0, 0: the centre). The drawing leans toward it. */
  pointer: (x: number, y: number) => void
  start: () => void
  stop: () => void
  dispose: () => void
}

const DEG = Math.PI / 180

/** Everything made here is tracked, so dispose() frees all of it. */
export function mountMark3D(canvas: HTMLCanvasElement, options: { palette: MarkPalette; width: number; height: number; still?: boolean }): MarkHandle {
  const geometries: BufferGeometry[] = []
  const materials: Material[] = []
  const lambert = (color: string) => { const m = new MeshLambertMaterial({ color }); materials.push(m); return m }
  const keep = <G extends BufferGeometry>(g: G) => { geometries.push(g); return g }

  const renderer = new WebGLRenderer({ canvas, alpha: true, antialias: true, powerPreference: 'low-power' })
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2))
  renderer.setSize(options.width, options.height, false)

  const scene = new Scene()
  const camera = new PerspectiveCamera(24, options.width / options.height, 0.1, 100)
  camera.position.set(0, 0, 9.4)
  // light from the top, at the reading start of an LTR page (the drawing is never mirrored)
  scene.add(new AmbientLight(0xffffff, 1.7))
  const sun = new DirectionalLight(0xffffff, 1.7)
  sun.position.set(-3, 6, 6)
  scene.add(sun)

  const body = new Group() // what turns, leans and floats
  scene.add(body)
  const shadow = new MeshBasicMaterial({ color: options.palette.ground, transparent: true, opacity: options.palette.groundOpacity })
  materials.push(shadow)
  const ground = new Mesh(keep(new CircleGeometry(1.55, 40)), shadow)
  ground.scale.set(1, 0.16, 1)
  ground.position.set(0.25, -1.32, -1)
  scene.add(ground)

  // the logo's strokes on its 56 × 36 grid; each tick one step nearer than the one before
  const k = 0.062
  const depth = 0.5
  const at = (x: number, y: number): [number, number] => [(x - 27) * k, (18 - y) * k]
  const tick = (dx: number, z: number, color: string, shade: string) => {
    const g = new Group()
    const top = lambert(color)
    const side = lambert(shade)
    const arm = (a: [number, number], b: [number, number]) => {
      const len = Math.hypot(b[0] - a[0], b[1] - a[1])
      const m = new Mesh(keep(new BoxGeometry(len, 0.4, depth)), [side, side, side, side, top, side])
      m.position.set((a[0] + b[0]) / 2, (a[1] + b[1]) / 2, 0)
      m.rotation.z = Math.atan2(b[1] - a[1], b[0] - a[0])
      g.add(m)
    }
    const cap = (p: [number, number]) => {
      // a hair deeper than the arms, so the two tops never fight for the same pixels
      const m = new Mesh(keep(new CylinderGeometry(0.2, 0.2, depth + 0.006, 24)), [side, top, side])
      m.rotation.x = 90 * DEG
      m.position.set(p[0], p[1], 0)
      g.add(m)
    }
    const [a, b, c] = [at(3 + dx, 19), at(11 + dx, 27), at(27 + dx, 9)]
    arm(a, b); arm(b, c); cap(a); cap(b); cap(c)
    g.position.z = z
    body.add(g)
  }
  tick(0, -0.42, options.palette.top[0], options.palette.side[0])
  tick(12, 0, options.palette.top[1], options.palette.side[1])
  tick(24, 0.42, options.palette.top[2], options.palette.side[2])
  // seen a little from above and from the end side, as in the flat drawing
  body.rotation.set(-24 * DEG, -22 * DEG, -5 * DEG)

  const base = { x: body.rotation.x, y: body.rotation.y }
  const lean = { x: 0, y: 0, tx: 0, ty: 0 }
  let frame = 0
  let began = 0
  let running = false

  function draw(now: number) {
    if (!began) began = now
    const t = (now - began) / 1000
    // lean toward the pointer (at most 6° and 10°), easing in
    lean.x += (lean.tx - lean.x) * 0.12
    lean.y += (lean.ty - lean.y) * 0.12
    const turn = options.still ? 0 : Math.sin(t * 0.5) * 6 * DEG // a slow turn, there and back
    body.rotation.x = base.x + lean.x * 6 * DEG
    body.rotation.y = base.y + turn + lean.y * 10 * DEG
    // floats 5 px over 4 seconds; the shadow tightens as it rises
    const lift = options.still ? 0 : (Math.sin((t * Math.PI) / 2) + 1) / 2
    body.position.y = lift * 0.1
    ground.scale.x = 1 - lift * 0.1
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
