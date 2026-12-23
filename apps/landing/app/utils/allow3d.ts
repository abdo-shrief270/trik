/**
 * Whether the 3D drawing may load (the same rule as the kit's allow3D, apps/web/layers/ui/utils/motion.ts). The flat
 * drawing stays with reduced motion, `Save-Data`, no WebGL, or a small device (under 4 GB or 4 cores).
 */
export function allow3D(env: { reduced: boolean; saveData: boolean; webgl: boolean; deviceMemory?: number; cores?: number; size: number }): boolean {
  if (env.reduced || env.saveData || !env.webgl) return false
  if (env.size < 40) return false
  if (env.deviceMemory !== undefined && env.deviceMemory < 4) return false
  if (env.cores !== undefined && env.cores < 4) return false
  return true
}
