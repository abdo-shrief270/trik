<script setup lang="ts">
import { RETURN_PARAMS, limitReached, numberName, readPending, sortNumbers, type WaNumber } from '../utils/whatsappSetup'

/**
 * Settings › WhatsApp where "Connect WhatsApp" is on (the `whatsapp_onboarding` feature): the numbers with their
 * health and the test number, the template manager and the template library. The tab is in the URL (?tab=).
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { numbers, active, limit, loaded, failed, reload } = useWhatsAppNumbers()
const { nameOf: teamNameOf, reload: reloadTeams } = useTeams()

const canManage = computed(() => can('whatsapp.numbers.manage'))
const canTemplates = computed(() => can('whatsapp.templates.view'))
onMounted(() => {
  void reload()
  void reloadTeams()
})

const sorted = computed(() => sortNumbers(numbers.value))
const real = computed(() => numbers.value.filter((n) => !n.test))
const testNumber = computed(() => active.value.find((n) => n.test) ?? null)
const full = computed(() => limitReached(limit.value))

// ---- tabs
const TABS = ['numbers', 'templates', 'library'] as const
const tabs = computed(() => TABS.filter((id) => id === 'numbers' || (canTemplates.value && active.value.length > 0)).map((id) => ({ id, label: t(`whatsapp.tabs.${id}`) })))
const tab = computed<string>({
  get: () => (tabs.value.some((x) => x.id === route.query.tab) ? (route.query.tab as string) : 'numbers'),
  set: (v) => void router.replace({ query: { ...route.query, tab: v === 'numbers' ? undefined : v, template: undefined } }),
})

// ---- connect: open on a first run, on a provider return, or when asked
const returning = RETURN_PARAMS.some((k) => typeof route.query[k] === 'string')
const connectOpen = ref(returning || route.query.connect === '1')
const connecting = ref(false)
const showConnect = computed(() => canManage.value && (connectOpen.value || connecting.value || (loaded.value && !failed.value && !real.value.some((n) => n.status === 'active'))))
function onConnected() {
  connecting.value = true
  connectOpen.value = true
}
function closeConnect() {
  connectOpen.value = false
  connecting.value = false
  if (route.query.connect) void router.replace({ query: { ...route.query, connect: undefined } })
}
// a signup left half-way in this browser (the person came back by hand): say so on the card's first step
const resumable = ref(false)
onMounted(() => (resumable.value = !returning && !!readPending(window.sessionStorage, session.workspaceId ?? '')))

// ---- one number's dialogs
const editing = ref<WaNumber | null>(null)
const editOpen = computed({ get: () => !!editing.value, set: (v) => { if (!v) editing.value = null } })
const testing = ref<WaNumber | null>(null)
const testOpen = computed({ get: () => !!testing.value, set: (v) => { if (!v) testing.value = null } })
const disconnecting = ref<WaNumber | null>(null)
const disconnectOpen = computed({ get: () => !!disconnecting.value, set: (v) => { if (!v) disconnecting.value = null } })
const disconnectBusy = ref(false)
async function disconnect() {
  const n = disconnecting.value
  if (!n?.id) return
  disconnectBusy.value = true
  try {
    await call(useApi().DELETE('/whatsapp/numbers/{number}', { params: { ...inWorkspace(), path: { number: n.id } } }))
    toast.success(t('whatsapp.disconnected', { number: numberName(n) }))
    disconnecting.value = null
    await reload()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    disconnectBusy.value = false
  }
}

// ---- health: a live alert refreshes the cards; a slow poll while live updates are down
const tick = ref(0)
const bump = settle(() => {
  tick.value++
  void reload()
}, 600)
onRealtime((e) => (e.type === 'whatsapp.number_alert' || e.type === 'resync') && bump())
let poll: ReturnType<typeof setInterval> | undefined
onMounted(() => (poll = setInterval(() => !realtimeConnected.value && document.visibilityState === 'visible' && bump(), 60_000)))
onBeforeUnmount(() => clearInterval(poll))

const limitText = computed(() => {
  const l = limit.value
  if (typeof l?.limit !== 'number') return ''
  const args = { used: formatNumber(l.used ?? 0, locale.value), limit: formatNumber(l.limit, locale.value), plan: l.plan ?? '' }
  return t(l.plan ? 'whatsapp.list.limitPlan' : 'whatsapp.list.limit', args)
})
</script>

<template>
  <div>
    <header>
      <h2 class="text-h2 font-bold">{{ t('whatsapp.title') }}</h2>
      <p class="mt-1 max-w-2xl text-body text-muted">{{ t('whatsapp.setupSub') }}</p>
    </header>

    <UiTabs v-if="tabs.length > 1" id="wa" v-model="tab" class="mt-5" :label="t('whatsapp.tabs.label')" :tabs="tabs" />

    <div :id="tabPanelId('wa', tab)" :role="tabs.length > 1 ? 'tabpanel' : undefined" :aria-labelledby="tabs.length > 1 ? tabDomId('wa', tab) : undefined" class="mt-6">
      <template v-if="tab === 'numbers'">
        <div v-if="!loaded" class="space-y-4"><UiSkeleton v-for="n in 2" :key="n" class="h-40 w-full !rounded-card" /></div>
        <UiErrorState v-else-if="failed && !numbers.length" :message="t('whatsapp.list.failed')" @retry="reload" />
        <div v-else class="space-y-5">
          <WaConnectFlow
            v-if="showConnect"
            :limit="limit"
            :closable="real.some((n) => n.status === 'active')"
            :has-test-number="!!testNumber"
            @connected="onConnected"
            @close="closeConnect"
            @templates="closeConnect(); tab = 'templates'"
          />
          <p v-if="showConnect && resumable && !connecting" class="-mt-2 text-caption text-muted">{{ t('whatsapp.onboard.resumable') }}</p>

          <UiCard v-if="!canManage && !numbers.length">
            <UiEmptyState icon="phone" :title="t('whatsapp.list.noneTitle')" :body="t('whatsapp.list.noneReadOnly')" />
          </UiCard>

          <section v-if="numbers.length" aria-labelledby="wa-numbers-title">
            <header class="flex flex-wrap items-end justify-between gap-3">
              <div class="min-w-0">
                <h3 id="wa-numbers-title" class="text-title font-bold">{{ t('whatsapp.numbers') }}</h3>
                <p v-if="limitText" class="mt-0.5 text-body" :class="full ? 'font-semibold text-warning' : 'text-muted'" data-limit>
                  {{ limitText }}
                  <NuxtLink v-if="full && limit?.source === 'plan'" to="/settings/billing" class="ms-1 font-semibold text-indigo hover:underline">{{ t('whatsapp.onboard.actions.billing') }}</NuxtLink>
                </p>
              </div>
              <UiButton v-if="canManage && !showConnect" data-add-number @click="connectOpen = true"><UiIcon name="plus" :size="16" />{{ t('whatsapp.list.add') }}</UiButton>
            </header>
            <ul class="mt-4 space-y-4">
              <li v-for="n in sorted" :key="n.id">
                <WaNumberCard :number="n" :can-manage="canManage" :team-name="teamNameOf(n.default_team_id)" :tick="tick" @edit="editing = n" @test="testing = n" @disconnect="disconnecting = n" />
              </li>
            </ul>
          </section>

          <WaTestNumber v-if="canManage || testNumber" :number="testNumber" :can-manage="canManage" @created="reload" />
        </div>
      </template>

      <WaTemplates v-else-if="tab === 'templates'" :numbers="active" @library="tab = 'library'" />
      <WaTemplateLibrary v-else :numbers="active" @used="(id) => router.replace({ query: { ...route.query, tab: 'templates', template: id } })" />
    </div>

    <WaNumberForm v-model="editOpen" :number="editing" @saved="reload" />

    <UiModal v-model="testOpen" size="md" :title="t('whatsapp.testMessage.title')">
      <p class="mb-4 text-body text-muted">{{ t('whatsapp.testMessage.body') }}</p>
      <WaTestMessage v-if="testing" :number="testing" />
      <template #footer><UiButton variant="secondary" @click="testing = null">{{ t('ui.close') }}</UiButton></template>
    </UiModal>

    <UiModal v-model="disconnectOpen" size="sm" :title="t('whatsapp.disconnectTitle', { number: disconnecting ? numberName(disconnecting) : '' })">
      <p class="text-body">{{ t('whatsapp.disconnectBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" :disabled="disconnectBusy" @click="disconnecting = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton variant="danger" :loading="disconnectBusy" @click="disconnect">{{ t('whatsapp.disconnect') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
