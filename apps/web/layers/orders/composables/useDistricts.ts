import type { DistrictLike } from '../utils/address'

/** Trik's own list of a governorate's areas, with their names in both languages; empty without a governorate, and when it can't be read (an area can still be typed). */
export function useDistricts(governorate: () => string): Ref<DistrictLike[]> {
  const { data } = useAsyncData(
    () => `districts:${governorate()}`,
    async () => {
      if (!governorate()) return []
      try {
        return (await call(useApi().GET('/addresses/districts', { params: { query: { governorate: governorate() } } }))).data ?? []
      } catch {
        return []
      }
    },
    { watch: [governorate], default: () => [] as DistrictLike[] },
  )
  return data as Ref<DistrictLike[]>
}
