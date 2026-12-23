<script setup lang="ts">
import type { ConsentSummary } from '../composables/useConsentSummary'

/** Beside the consent page: who gets which kind of message, how an import works, and the latest opt-ins and opt-outs. */
defineProps<{ recent: ConsentSummary['recent']; timeZone: string }>()
const { t, te, locale } = useI18n()
const { can } = usePermissions()
const named = (c: ConsentSummary['recent'][number]['contact']) => c?.name || (isMaskedPhone(c?.phone) ? c?.phone : formatPhone(c?.phone)) || '—'
const RULES = ['format', 'normalised', 'optedOut', 'repeat'] as const
const source = (s: string) => (te(`consent.source.${s}`) ? t(`consent.source.${s}`) : t('consent.source.manual'))
</script>

<template>
  <div class="flex flex-col gap-3">
    <section class="rounded-card border border-line bg-surface px-3.5 py-3">
      <h2 class="text-title font-semibold">{{ t('campaigns.wizard.audience.rulesTitle') }}</h2>
      <ul class="mt-2 flex flex-col gap-2 text-caption">
        <li v-for="p in (['marketing', 'utility'] as const)" :key="p"><UiChip>{{ t(`campaigns.category.${p}`) }}</UiChip> {{ t(`campaigns.wizard.audience.rule.${p}`) }}</li>
      </ul>
      <p class="mt-2 text-caption text-muted">{{ t('campaigns.wizard.audience.rulesHelp') }}</p>
    </section>
    <section class="rounded-card border border-line bg-surface px-3.5 py-3">
      <h2 class="text-title font-semibold">{{ t('consent.import.rules.title') }}</h2>
      <ul class="mt-2 flex flex-col gap-2 text-caption">
        <li v-for="r in RULES" :key="r" class="flex items-start gap-2"><UiIcon name="check" :size="14" class="mt-0.5 text-success" /><span>{{ t(`consent.import.rules.${r}`) }}</span></li>
      </ul>
    </section>
    <section v-if="recent.length" class="rounded-card border border-line bg-surface px-3.5 py-3">
      <h2 class="text-title font-semibold">{{ t('consent.recent.title') }}</h2>
      <ul>
        <li v-for="r in recent.slice(0, 8)" :key="r.id" class="flex items-start gap-2.5 border-b border-line-soft py-2.5 last:border-b-0">
          <UiAvatar :id="r.contact?.id" :name="r.contact?.name || '?'" size="xs" />
          <span class="min-w-0 flex-1">
            <NuxtLink v-if="r.contact?.id && can('contacts.contacts.view')" :to="`/contacts/${r.contact?.id}`" class="block truncate font-medium hover:underline"><bdi>{{ named(r.contact) }}</bdi></NuxtLink>
            <span v-else class="block truncate font-medium"><bdi>{{ named(r.contact) }}</bdi></span>
            <span class="block text-caption text-muted">{{ source(r.source) }} · {{ formatDateTime(r.created_at, locale, timeZone) }}</span>
          </span>
          <UiChip :tone="r.status === 'granted' ? 'ok' : 'bad'">{{ t(`consent.entry.${r.status}`) }}</UiChip>
        </li>
      </ul>
      <NuxtLink v-if="can('contacts.contacts.view')" to="/contacts" class="mt-1 inline-block text-caption text-indigo hover:underline">{{ t('consent.recent.all') }}</NuxtLink>
    </section>
  </div>
</template>
