<script setup lang="ts">
import { flagChip, refusalFacts, type ContactFlag } from '../utils/customers'

/**
 * A customer's risk flags (#79): what each means, the numbers behind a refusals flag, and the team's reason for a
 * manual one. `compact` is the version of a list row and a title (chips only, the detail in the hover title).
 */
defineProps<{ flags: ContactFlag[]; compact?: boolean }>()
const { t, locale } = useI18n()
const when = useWhen()
const num = (n: number) => formatNumber(n, locale.value)
function detail(flag: ContactFlag): string {
  const facts = refusalFacts(flag)
  if (facts) return t('customers.flags.refusalsFacts', { refused: num(facts.refused), finished: num(facts.finished) }, facts.finished)
  if (flag.code === 'manual') return flag.reason || t('customers.flags.manualNoReason')
  return t(`customers.flags.explain.${flag.code}`)
}
</script>

<template>
  <ul v-if="compact" class="flex flex-wrap gap-1.5" :aria-label="t('customers.flags.title')">
    <li v-for="f in flags" :key="f.code">
      <UiChip :tone="flagChip(f.code)" :title="detail(f)">{{ t(`customers.flags.code.${f.code}`) }}</UiChip>
    </li>
  </ul>
  <ul v-else class="space-y-3">
    <li v-for="f in flags" :key="f.code" class="flex items-start gap-2.5">
      <UiIcon :name="f.code === 'manual' ? 'flag' : 'alert'" :size="15" class="mt-0.5 shrink-0" :class="flagChip(f.code) === 'bad' ? 'text-danger' : 'text-warning'" />
      <div class="min-w-0 flex-1">
        <p class="text-body font-medium">{{ t(`customers.flags.code.${f.code}`) }}</p>
        <p class="text-caption text-muted"><bdi>{{ detail(f) }}</bdi></p>
        <p v-if="f.at" class="text-caption text-muted"><bdi>{{ when.cell(f.at) }}</bdi></p>
      </div>
      <slot :flag="f" />
    </li>
  </ul>
</template>
