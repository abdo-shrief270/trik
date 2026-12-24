<script setup lang="ts">
import { tipPlace } from '../utils/featurePages'

/**
 * The one tip of a feature that was just turned on (W61): "New: Automations", one sentence, "Got it". Never a tour.
 * On a desktop it sits beside the feature's item in the rail; where the rail is not on screen (a phone) it is a
 * card at the top of the page, so put it first inside the page:
 *
 *   <FeatureNewTip v-if="intro.tip.value" feature="automations" @done="intro.gotIt()" />
 *
 * It never takes the keyboard and never covers the page's own controls for long: "Got it" or Esc puts it away.
 */
const props = defineProps<{ feature: string }>()
const emit = defineEmits<{ done: [] }>()
const { t, te, locale } = useI18n()
const { info, name } = useFeaturePage(() => props.feature)
const body = computed(() => (te(`featurePage.new.tips.${props.feature}`) ? t(`featurePage.new.tips.${props.feature}`) : t('featurePage.new.tips.general')))

const place = ref<{ top: number; inlineStart: number } | null>(null)
function measure() {
  const to = info.value.to
  const links = to ? Array.from(document.querySelectorAll<HTMLElement>(`nav a[href="${to}"]`)) : []
  // the rail's item (the rail is the one narrow nav); the side panel and the phone tabs are not anchors
  const anchor = links.find((el) => el.offsetParent !== null && (el.closest('nav')?.clientWidth ?? Infinity) <= 64)
  place.value = tipPlace(anchor ? anchor.getBoundingClientRect() : null, { width: window.innerWidth, height: window.innerHeight }, locale.value === 'ar')
}
let frame = 0
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && place.value && !e.defaultPrevented) emit('done')
}
onMounted(() => {
  // the rail draws the item in the same moment the feature list arrives: look for it once that is on screen
  measure()
  frame = requestAnimationFrame(measure)
  window.addEventListener('resize', measure)
  window.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  cancelAnimationFrame(frame)
  window.removeEventListener('resize', measure)
  window.removeEventListener('keydown', onKey)
})
watch(locale, () => nextTick(measure))
</script>

<template>
  <Teleport v-if="place" to="body">
    <aside class="ui-rise fixed z-sticky w-72 rounded-card border border-line bg-surface-raised p-3.5 shadow-3" :style="{ top: `${place.top}px`, insetInlineStart: `${place.inlineStart}px` }" :aria-label="t('featurePage.new.label')">
      <p class="flex items-center gap-2 font-semibold"><span class="size-2 shrink-0 rounded-pill bg-indigo" aria-hidden="true" />{{ t('featurePage.new.tipTitle', { name }) }}</p>
      <p class="mt-1 text-caption text-muted">{{ body }}</p>
      <div class="mt-2.5 flex items-center justify-between gap-3">
        <UiButton size="sm" @click="emit('done')">{{ t('featurePage.new.gotIt') }}</UiButton>
        <span class="text-caption text-muted">{{ t('featurePage.new.only') }}</span>
      </div>
    </aside>
  </Teleport>
  <aside v-else class="rounded-card border border-indigo bg-surface-selected p-3.5" :aria-label="t('featurePage.new.label')">
    <p class="flex items-center gap-2 font-semibold"><span class="size-2 shrink-0 rounded-pill bg-indigo" aria-hidden="true" />{{ t('featurePage.new.tipTitleOn', { name }) }}</p>
    <p class="mt-1 text-caption text-soft">{{ body }}</p>
    <div class="mt-2.5 flex items-center justify-between gap-3">
      <UiButton @click="emit('done')">{{ t('featurePage.new.gotIt') }}</UiButton>
      <span class="text-caption text-muted">{{ t('featurePage.new.only') }}</span>
    </div>
  </aside>
</template>
