<script setup lang="ts">
import type { PropType } from 'vue'
import type { ChipTone } from '../utils/kit'

/**
 * A status chip: square-ish, tinted, medium weight. `tone` says what it means, not a colour:
 * `ok` (good news), `warn` (waiting, needs attention), `bad` (a problem), `info` (in progress), `mute` (neutral),
 * `out` (an outline: an order number, a count) and `trik` (the lime "Trik'd" chip: a confirmed order, nothing else).
 *
 *   <UiChip tone="warn">{{ t('order.status.awaitingDeposit') }}</UiChip>
 *   <UiChip tone="out" dir="ltr">#1052</UiChip>
 *   <UiChip tone="trik">{{ t('ui.trikd') }}</UiChip>
 *
 * `trik` draws the flat mark before its text; the animated version (the confirm signature) is UiTrikChip.
 * `icon` puts a glyph before the text. Colour is never the only signal: the chip always carries words.
 */
defineProps({
  tone: { type: String as PropType<ChipTone>, default: 'mute' },
  icon: { type: String as PropType<IconName>, default: undefined },
})
</script>

<template>
  <span class="inline-flex items-center gap-1 rounded-chip px-1.5 text-xs font-medium whitespace-nowrap" :class="[CHIP_TONE[tone], tone === 'out' ? 'leading-[18px]' : 'leading-5']">
    <BrandMark v-if="tone === 'trik'" tone="current" :size="16" />
    <UiIcon v-else-if="icon" :name="icon" :size="12" />
    <slot />
  </span>
</template>
