import type { DistrictLike } from '../utils/address'

/**
 * Trik's own list of a governorate's areas, with their names in both languages; empty without a governorate, and when it can't
 * be read (an area can still be typed). While another governorate's list is on its way (`waiting`), the last one's is not shown:
 * on a slow connection its areas would pass for the new one's.
 */
export function useDistricts(governorate: () => string): { districts: ComputedRef<DistrictLike[]>; waiting: ComputedRef<boolean> } {
  const { data, status } = useAsyncData(
    () => `districts:${governorate()}`,
    async () => {
      const of = governorate()
      if (!of) return []
      try {
        return (await call(useApi().GET('/addresses/districts', { params: { query: { governorate: of } } }))).data ?? []
      } catch {
        return []
      }
    },
    { watch: [governorate], default: () => [] as DistrictLike[] },
  )
  const districts = computed(() => (data.value as DistrictLike[]).filter((d) => d.governorate === governorate()))
  return { districts, waiting: computed(() => !!governorate() && !districts.value.length && status.value === 'pending') }
}
