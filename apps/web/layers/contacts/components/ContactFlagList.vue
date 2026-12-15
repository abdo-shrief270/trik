<script setup lang="ts">
import { flagTone, refusalFacts, type ContactFlag } from '../utils/customers'

/**
 * A customer's risk flags (#79): what each means, the numbers behind a refusals flag, and the team's reason for a
 * manual one. `compact` is the inbox panel's version (chips only, the detail in the title).
 */
defineProps<{ flags: ContactFlag[]; compact?: boolean }>()
const { t, locale } = useI18n()
const num = (n: number) => formatNumber(n, locale.value)
function detail(flag: ContactFlag): string {
  const facts = refusalFacts(flag)
  if (facts) return t('customers.flags.refusalsFacts', { refused: num(facts.refused), finished: num(facts.finished) })
  if (flag.code === 'manual') return flag.reason || t('customers.flags.manualNoReason')
  return t(`customers.flags.explain.${flag.code}`)
}
</script>

<template>
  <ul v-if="compact" class="flex flex-wrap gap-1.5" :aria-label="t('customers.flags.title')">
    <li v-for="f in flags" :key="f.code">
      <UiBadge :tone="flagTone(f.code)" :title="detail(f)"><UiIcon :name="f.code === 'manual' ? 'flag' : 'alert'" :size="12" />{{ t(`customers.flags.code.${f.code}`) }}</UiBadge>
    </li>
  </ul>
  <ul v-else class="space-y-3">
    <li v-for="f in flags" :key="f.code" class="flex items-start gap-3">
      <span class="mt-0.5 grid size-8 shrink-0 place-items-center rounded-full" :class="f.code === 'manual' ? 'bg-warning-bg text-warning' : 'bg-danger-bg text-danger'"><UiIcon :name="f.code === 'manual' ? 'flag' : 'alert'" :size="16" /></span>
      <div class="min-w-0 flex-1">
        <p class="text-body font-semibold">{{ t(`customers.flags.code.${f.code}`) }}</p>
        <p class="text-caption text-muted" dir="auto">{{ detail(f) }}</p>
        <p v-if="f.at" class="text-caption text-muted"><bdi>{{ formatDate(f.at, locale, 'medium') }}</bdi></p>
      </div>
      <slot :flag="f" />
    </li>
  </ul>
</template>
