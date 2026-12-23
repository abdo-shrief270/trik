<script setup lang="ts">
/**
 * The confirm signature (M6): the one moment that gets one. When `playing` turns true the chip's words become
 * "Trik'd", the first two ticks draw (120 ms each), the third draws slower, the chip floods lime and one short ring
 * leaves it: under 700 ms, and nothing waits for it (the request went out at the press). Before that it shows the
 * `#before` slot as an ordinary chip (`before-tone`).
 *
 *   <UiTrikChip :playing="trikd.phase.value !== 'idle'" before-tone="warn">
 *     <template #before>{{ t('order.status.awaitingConfirmation') }}</template>
 *   </UiTrikChip>
 *
 * With reduced motion the chip simply reads Trik'd. The word is announced once (role="status") when it appears.
 * Drive it with `useTrikd()`; a chip that was confirmed earlier is just `<UiChip tone="trik">`.
 */
import type { ChipTone } from '../utils/kit'

withDefaults(defineProps<{ playing?: boolean; beforeTone?: ChipTone; label?: string }>(), { playing: false, beforeTone: 'mute', label: undefined })
const { t } = useI18n()
</script>

<template>
  <span class="inline-flex" :role="playing ? 'status' : undefined">
    <span v-if="playing" class="ui-trik-play relative inline-flex items-center gap-1 rounded-chip bg-lime px-1.5 text-xs leading-5 font-medium whitespace-nowrap text-on-lime">
      <BrandMark tone="current" :size="16" />{{ label ?? t('ui.trikd') }}
    </span>
    <UiChip v-else :tone="beforeTone"><slot name="before" /></UiChip>
  </span>
</template>
