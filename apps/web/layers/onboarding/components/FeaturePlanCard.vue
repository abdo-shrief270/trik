<script setup lang="ts">
/**
 * The plan that unlocks a locked feature, and the way to it (W60): its price and what it gives, from the API; the
 * upgrade buttons for someone who may change the plan; who to ask for everyone else. Drawn in the end panel on a
 * desktop and inside the page below 1200 px.
 */
const props = defineProps<{ feature: string }>()
const { t, locale } = useI18n()
const { name, plan, planName, current, limits, canUpgrade, owner } = useFeaturePage(() => props.feature)
const { busy, asked, askOwner } = useFeatureRequests(() => props.feature)
const session = useSessionStore()
const isOwner = computed(() => session.workspace?.role === 'owner')
const whatsapp = useRuntimeConfig().public.supportWhatsapp as string | undefined
const n = (v: number) => formatNumber(v, locale.value)
</script>

<template>
  <div class="flex flex-col gap-2.5">
    <section v-if="planName" class="rounded-card border border-line bg-surface p-3.5" :aria-label="t('featurePage.locked.asideLabel')">
      <h2 class="text-title font-semibold">{{ t('featurePage.locked.plan', { plan: planName }) }}</h2>
      <template v-if="plan">
        <p class="mt-1"><strong class="text-h2 font-bold">{{ money(plan.monthly_price, locale, plan.currency) }}</strong> <span class="text-muted">{{ t('featurePage.locked.perMonth') }}</span></p>
        <p v-if="current && current.key !== plan.key" class="mt-0.5 text-caption text-muted">{{ t('featurePage.locked.current', { plan: planLabel(current, locale), price: money(current.monthly_price, locale, current.currency) }) }}</p>
        <ul v-if="limits.length" class="mt-3 flex flex-col gap-2.5" :aria-label="t('featurePage.locked.limits.label')">
          <li v-for="l in limits" :key="l.id" class="flex items-start gap-2.5">
            <UiIcon name="check" :size="14" class="mt-1 shrink-0 text-success" />
            <span class="min-w-0">{{ t(`featurePage.locked.limits.${l.id}`, { n: n(l.value) }, l.value) }} <span v-if="l.today !== null" class="text-caption text-muted">{{ t('featurePage.locked.limits.today', { n: n(l.today) }) }}</span></span>
          </li>
        </ul>
      </template>
    </section>

    <section v-if="canUpgrade" class="rounded-card border border-line bg-surface p-3.5">
      <h2 class="text-title font-semibold">{{ t('featurePage.locked.upgrade') }}</h2>
      <div class="mt-3 flex flex-col gap-2">
        <UiButton block to="/settings/billing">{{ planName ? t('featurePage.locked.upgradeTo', { plan: planName }) : t('featurePage.locked.seePlans') }}</UiButton>
        <UiButton v-if="planName" block variant="secondary" to="/settings/billing">{{ t('featurePage.locked.compare') }}</UiButton>
      </div>
      <p class="mt-3 text-caption text-muted">{{ t('featurePage.locked.opens', { name }) }}</p>
    </section>
    <section v-else class="rounded-card border border-line bg-surface p-3.5">
      <h2 class="text-title font-semibold">{{ t('featurePage.locked.memberTitle') }}</h2>
      <p class="mt-1 text-caption text-muted">{{ owner ? t('featurePage.locked.memberBody', { owner }) : t('featurePage.locked.memberBodyNoName') }}</p>
      <p v-if="asked" class="mt-3 flex items-center gap-2 font-medium text-success" role="status"><UiIcon name="check" :size="16" />{{ t('featurePage.requests.asked') }}</p>
      <UiButton v-else-if="!isOwner" block class="mt-3" :loading="busy" data-ask-owner @click="askOwner">{{ owner ? t('featurePage.requests.ask', { owner }) : t('featurePage.requests.askNoName') }}</UiButton>
    </section>

    <p v-if="whatsapp" class="px-0.5 text-caption text-muted">
      {{ t('featurePage.locked.questions') }}
      <a :href="`https://wa.me/${whatsapp}`" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('featurePage.locked.talk') }}</a>
    </p>
  </div>
</template>
