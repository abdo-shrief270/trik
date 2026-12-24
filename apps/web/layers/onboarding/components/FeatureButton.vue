<script setup lang="ts">
/**
 * A button of a flagged feature on another page (M9), in whatever state the feature is in for this seller:
 *
 *   <FeatureButton feature="deposits" variant="secondary" size="sm" @click="askDeposit">
 *     <UiIcon name="coin" :size="14" />{{ t('order.askDeposit') }}
 *   </FeatureButton>
 *
 * - on: the button, as written; new: the same, with the dot;
 * - locked: stays clickable and opens a note that names the plan (never an error, never a dead button);
 * - coming soon: disabled, with the word Soon; hidden: not drawn, and no gap is left.
 *
 * It is a courtesy: the API still refuses a feature that is off. Other attributes go to the button.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps<{ feature: string }>()
const emit = defineEmits<{ click: [event: MouseEvent] }>()
const { t } = useI18n()
const { view, mark } = useFeatures()
const { name, planName, canUpgrade } = useFeaturePage(() => props.feature)
const state = computed(() => view(props.feature))
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const noteId = useId()

function outside(e: Event) {
  if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = false
}
onMounted(() => document.addEventListener('pointerdown', outside))
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside))
</script>

<template>
  <UiButton v-if="state === 'on'" v-bind="$attrs" @click="emit('click', $event)">
    <slot /><UiFeatureMark v-if="mark(feature) === 'new'" state="new" />
  </UiButton>
  <UiButton v-else-if="state === 'coming_soon'" v-bind="$attrs" disabled>
    <slot /><UiFeatureMark state="soon" />
  </UiButton>
  <span v-else-if="state === 'locked'" ref="root" class="relative inline-flex" @keydown.esc="open = false">
    <UiButton v-bind="$attrs" :aria-expanded="open" :aria-controls="noteId" @click="open = !open">
      <slot /><UiFeatureMark state="locked" />
    </UiButton>
    <span v-if="open" :id="noteId" role="status" class="absolute start-0 top-full z-menu mt-1.5 block w-72 max-w-[80vw] rounded-card border border-line bg-surface-raised p-3 text-start shadow-3">
      <strong class="block font-semibold">{{ planName ? t('featurePage.button.lockedTitlePlan', { name, plan: planName }) : t('featurePage.button.lockedTitle', { name }) }}</strong>
      <span class="mt-0.5 block text-caption text-muted">{{ canUpgrade ? t('featurePage.button.lockedBody') : t('featurePage.button.askOwner') }}</span>
      <NuxtLink v-if="canUpgrade" to="/settings/billing" class="mt-2 inline-block text-caption text-indigo hover:underline">{{ t('featurePage.button.seePlan') }}</NuxtLink>
    </span>
  </span>
</template>
