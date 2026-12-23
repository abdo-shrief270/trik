<script setup lang="ts">
/**
 * The whole road, Chat to Profit. At rest the second step (Trik'd) is the marked one, as drawn. On wide screens with
 * motion allowed, GSAP + ScrollTrigger (loaded only then) move the mark along the road as the section scrolls by.
 */
const { t } = useI18n()
const { list } = useCopy()
const steps = computed(() => list<{ name: string; body: string }>('road.steps'))

const TRIKD = 1
const section = ref<HTMLElement | null>(null)
const fill = ref<HTMLElement | null>(null)
const active = ref(TRIKD)
const scrubbing = ref(false)

const MEDIA = '(min-width: 1200px) and (prefers-reduced-motion: no-preference)'
let cleanup: (() => void) | undefined
let unmounted = false

onMounted(async () => {
  if (!window.matchMedia(MEDIA).matches) return
  const [{ gsap }, { ScrollTrigger }] = await Promise.all([import('gsap'), import('gsap/ScrollTrigger')])
  if (unmounted || !section.value || !fill.value) return
  gsap.registerPlugin(ScrollTrigger)

  const lenis = useNuxtApp().$lenis
  const onScroll = () => ScrollTrigger.update()
  lenis?.on('scroll', onScroll)

  const mm = gsap.matchMedia()
  mm.add(MEDIA, () => {
    scrubbing.value = true
    gsap.fromTo(fill.value, { scaleX: 0 }, {
      scaleX: 1,
      ease: 'none',
      scrollTrigger: {
        trigger: section.value,
        scrub: 0.6,
        start: 'top 75%',
        end: 'bottom 55%',
        onUpdate: (self) => (active.value = Math.min(steps.value.length - 1, Math.floor(self.progress * steps.value.length))),
      },
    })
    return () => { scrubbing.value = false; active.value = TRIKD }
  })
  cleanup = () => {
    lenis?.off('scroll', onScroll)
    mm.revert()
  }
})
onBeforeUnmount(() => {
  unmounted = true
  cleanup?.()
})
</script>

<template>
  <section ref="section" class="wrap py-13 md:py-22">
    <h2 v-reveal class="h-section max-w-[18em]">{{ t('road.title') }}</h2>

    <div class="relative mt-7 desk:mt-10">
      <!-- the road fills as the section scrolls by (wide screens, motion allowed) -->
      <div class="absolute inset-x-0 top-0 hidden h-[3px] overflow-hidden desk:block" :class="scrubbing ? '' : 'invisible'" aria-hidden="true">
        <div ref="fill" class="h-full origin-left bg-indigo-soft-fill rtl:origin-right" />
      </div>
      <ol class="grid grid-cols-1 desk:grid-cols-7 desk:gap-5">
        <li
          v-for="(s, i) in steps"
          :key="i"
          class="relative flex gap-3.5 border-t border-line py-3.5 transition-colors duration-glide desk:block desk:border-t-[3px] desk:pt-4 desk:pb-0"
          :class="active === i ? 'desk:border-indigo' : ''"
        >
          <span class="grid size-7 flex-none place-items-center rounded-full text-[14px] font-semibold desk:hidden" :class="i === TRIKD ? 'bg-indigo text-white' : 'bg-surface-sunken text-soft'" dir="ltr" aria-hidden="true">{{ i + 1 }}</span>
          <div>
            <h3 class="font-display text-[18px] font-bold">{{ s.name }}</h3>
            <p class="mt-1 text-[14.5px] text-muted desk:mt-1.5">{{ s.body }}</p>
          </div>
        </li>
      </ol>
    </div>
  </section>
</template>

<style scoped>
.bg-indigo-soft-fill { background: var(--trik-color-indigo-soft-border); }
</style>
