<script setup lang="ts">
import { shownPhone, type ContactProfile } from '../utils/customers'
import { reasonTone, sortReasons } from '../../inbox/utils/merge'

/** "Possible duplicate" on a customer's page (W11): the best match, and the review and merge dialog (W63). Nothing when there is none. */
const props = defineProps<{ contact: ContactProfile }>()
/** `merged`: with the id of the profile that stays (it may be the other one). */
const emit = defineEmits<{ merged: [keeper: string] }>()
const { t, locale } = useI18n()
const { allowed } = useMergeAccess()
const { candidates, reload } = useDuplicateCandidates(() => props.contact.id, () => allowed.value)
const best = computed(() => candidates.value[0] ?? null)
const open = ref(false)
const id = useId()
</script>

<template>
  <section v-if="allowed && best" class="rounded-card border border-line px-4 py-3" :aria-labelledby="id">
    <h2 :id="id" class="font-semibold">{{ t('customers.duplicate.title') }}</h2>
    <div class="mt-2.5 flex items-center gap-2.5">
      <UiAvatar :id="best.contact.id" :name="best.contact.name || '?'" size="sm" />
      <div class="min-w-0 flex-1">
        <NuxtLink :to="`/contacts/${best.contact.id}`" class="block truncate font-medium hover:underline"><bdi>{{ best.contact.name || t('contacts.noName') }}</bdi></NuxtLink>
        <bdi dir="ltr" class="text-caption text-muted">{{ shownPhone(best.contact.phone, formatPhone) }}</bdi>
      </div>
      <span class="flex flex-wrap justify-end gap-1"><UiChip v-for="r in sortReasons(best.reasons)" :key="r" :tone="reasonTone(r)">{{ t(`customerSafety.merge.reason.${r}`) }}</UiChip></span>
    </div>
    <p class="mt-2 text-caption text-muted">{{ t('customers.duplicate.body') }}</p>
    <div class="mt-2.5 flex flex-wrap items-center gap-2">
      <UiButton size="sm" variant="secondary" data-merge @click="open = true">{{ t('customers.duplicate.review') }}</UiButton>
      <UiButton size="sm" variant="ghost" to="/contacts/duplicates">{{ candidates.length > 1 ? t('customers.duplicate.others', { n: formatNumber(candidates.length - 1, locale) }) : t('customers.duplicate.all') }}</UiButton>
    </div>
    <CustomerMergeDialog v-model="open" :contact="contact" @merged="(result) => { reload(); emit('merged', result.target_id) }" />
  </section>
</template>
