<script setup lang="ts">
import { numberName, numberPhone, qualityKey, tierLimit } from '../../settings/utils/whatsappSetup'

/** Setup, step 1 (W51): connect the number, or a test number to try everything first; then what is connected. */
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn } = useFeatures()
const { active, reload, loaded } = useWhatsAppNumbers()
onMounted(() => void reload())
const real = computed(() => active.value.filter((n) => !n.test))
const test = computed(() => active.value.find((n) => n.test) ?? null)
const adding = ref(false)
// a connection made here keeps its card open (the test message) until the person moves on
const connect = computed(() => adding.value || !real.value.length)
const mayManage = computed(() => can('whatsapp.numbers.manage'))
const line = (n: (typeof real.value)[number]) => {
  const tier = tierLimit(n.health?.messaging_tier)
  const quality = qualityKey(n.health?.quality_rating)
  return [n.label ? numberPhone(n) : '', quality === 'unknown' ? '' : t('setup.whatsapp.quality', { quality: t(`whatsapp.health.quality.${quality}`) }), typeof tier === 'number' ? t('setup.whatsapp.tier', { n: formatNumber(tier, locale.value) }) : ''].filter(Boolean).join(' · ')
}
const creating = ref(false)
async function createTest() {
  if (creating.value) return
  creating.value = true
  try {
    await call(useApi().POST('/whatsapp/test-number', { params: inWorkspaceOnce() }))
    toast.success(t('whatsapp.testNumber.created'))
    await reload()
    emit('changed')
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <section v-for="n in connect && !adding ? [] : real" :key="n.id" class="flex flex-wrap items-center gap-3 rounded-card border border-line bg-surface p-4">
      <span class="grid size-9 shrink-0 place-items-center rounded-control bg-success-bg text-success"><UiIcon name="chat" :size="18" /></span>
      <div class="min-w-0 flex-1"><p class="font-semibold">{{ t('whatsapp.connected') }}</p><p class="text-caption text-muted"><bdi>{{ numberName(n) }}</bdi><template v-if="line(n)"> · <span>{{ line(n) }}</span></template></p></div>
      <UiChip tone="ok" icon="check">{{ t('stores.status.active') }}</UiChip>
    </section>

    <section class="rounded-card border-line bg-surface md:border md:p-6">
      <slot name="head" />
      <UiSkeletonRows v-if="!loaded" class="mt-4" shape="lines" :rows="4" />
      <UiAlert v-else-if="!mayManage" class="mt-4">{{ t('setup.askAdmin') }}</UiAlert>
      <template v-else-if="connect">
        <!-- where the guided signup is not turned on, the number is connected in Settings, as before -->
        <ConnectWhatsApp v-if="optIn('whatsapp_onboarding')" class="mt-4" @connected="adding = true; emit('changed')" />
        <UiButton v-else class="mt-4" to="/settings/whatsapp">{{ t('home.steps.whatsapp.action') }}</UiButton>
      </template>
      <div v-else class="mt-4"><slot name="next" /></div>
    </section>

    <section v-if="mayManage && !real.length && optIn('whatsapp_onboarding')" class="flex flex-wrap items-center gap-3 rounded-card border border-line bg-surface p-4">
      <span class="grid size-9 shrink-0 place-items-center rounded-control bg-surface-sunken text-soft"><UiIcon name="flask" :size="18" /></span>
      <div class="min-w-0 flex-1 basis-64"><p class="font-semibold">{{ t('setup.whatsapp.notReady') }}</p><p class="text-caption text-muted">{{ t(test ? 'setup.whatsapp.testHave' : 'setup.whatsapp.testBody') }}</p></div>
      <UiButton v-if="test" variant="secondary" class="max-md:w-full" to="/settings/whatsapp">{{ t('setup.whatsapp.testOpen') }}</UiButton>
      <UiButton v-else variant="secondary" class="max-md:w-full" :loading="creating" :disabled="session.suspended" data-create-test @click="createTest">{{ t('whatsapp.testNumber.create') }}</UiButton>
    </section>
    <UiAlert icon="card" :title="t('setup.fees.title')">{{ t('setup.fees.body') }} <a :href="helpUrl('costs-and-budget', locale)" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('campaigns.fees.how') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></UiAlert>
  </div>
</template>
