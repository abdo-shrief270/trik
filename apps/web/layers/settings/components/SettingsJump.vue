<script setup lang="ts">
/**
 * The sections of a long settings page, under its top bar: each leads to a card on the same page (`id="…"`), and the
 * one being read is marked. Everything stays on one page, so an unsaved change is never on a hidden tab.
 *
 *   <template #tabs><SettingsJump :label="t('…')" :sections="[{ id: 'members', label: t('…'), count: 5 }]" /></template>
 */
const props = defineProps<{ label: string; sections: { id: string; label: string; count?: number | null }[] }>()
const { locale } = useI18n()
const route = useRoute()
const reduced = useReducedMotion()
const current = ref(props.sections[0]?.id)
let jumping = 0

function go(id: string) {
  const el = document.getElementById(id)
  if (!el) return
  jumping = Date.now()
  current.value = id
  el.scrollIntoView({ block: 'start', behavior: reduced.value ? 'auto' : 'smooth' })
  if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '-1')
  el.focus({ preventScroll: true })
}
function onScroll() {
  if (Date.now() - jumping < 700) return // the scroll we started ourselves
  const seen = props.sections.filter((s) => { const el = document.getElementById(s.id); return el && el.getBoundingClientRect().top < 220 })
  current.value = seen.at(-1)?.id ?? props.sections[0]?.id
}
onMounted(() => {
  document.addEventListener('scroll', onScroll, { capture: true, passive: true })
  // a link to one section (…#invitations, or the older ?tab=…), once it is on the page
  const wanted = route.hash.slice(1) || (typeof route.query.tab === 'string' ? route.query.tab : '')
  if (!props.sections.some((s) => s.id === wanted)) return
  let tries = 0
  const timer = setInterval(() => { if (document.getElementById(wanted) || ++tries > 20) { clearInterval(timer); go(wanted) } }, 150)
  onBeforeUnmount(() => clearInterval(timer))
})
onBeforeUnmount(() => document.removeEventListener('scroll', onScroll, { capture: true }))
</script>

<template>
  <nav :aria-label="label" class="-mx-1 flex gap-4 overflow-x-auto px-1 [scrollbar-width:none]">
    <a
      v-for="s in sections" :key="s.id" :href="`#${s.id}`" :aria-current="current === s.id ? 'true' : undefined"
      class="flex h-10 shrink-0 items-center gap-1.5 border-b-2 font-medium whitespace-nowrap -outline-offset-2 max-md:h-11"
      :class="current === s.id ? 'border-indigo text-indigo' : 'border-transparent text-muted hover:text-ink'" @click.prevent="go(s.id)"
    >{{ s.label }}<span v-if="s.count != null" class="text-caption font-normal text-muted">{{ formatNumber(s.count, locale) }}</span></a>
  </nav>
</template>
